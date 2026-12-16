<?php

/**
 * Copyright (c) 2017-present, Emile Silas Sare
 *
 * This file is part of OZone package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace OZONE\Core\Auth\Services;

use Override;
use OZONE\Core\App\Service;
use OZONE\Core\App\Settings;
use OZONE\Core\Auth\AuthUserDataStore;
use OZONE\Core\Auth\Interfaces\AccountServiceInterface;
use OZONE\Core\Auth\Interfaces\AuthUserInterface;
use OZONE\Core\Auth\TwoFactor\Channels\TotpChannel;
use OZONE\Core\Auth\TwoFactor\TOTP;
use Gobl\DBAL\Types\TypeString;
use OZONE\Core\Crypt\Password;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Forms\Form;
use OZONE\Core\Http\Response;
use OZONE\Core\REST\ApiDoc;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;

/**
 * Two-step sign-in, turned on and off by the signed-in user: what OZone checks at sign-in
 * ({@see \OZONE\Core\Auth\Auth2FA}), set up from the user's own settings.
 *
 * Turning it on with an authenticator app is two steps, so a user is never left with a secret
 * their app does not hold: `start` makes a secret and answers it with its `otpauth://` address,
 * kept aside; `confirm` takes a code the app computed from it, and only then is two-step sign-in
 * on. A pending secret takes `OZ_2FA_CODE_TRY_MAX` wrong codes and is then dropped, so a code
 * cannot be guessed against it. Turning it off asks for the password: a stolen session is not
 * enough to remove the second step.
 */
final class TwoFactorSetup extends Service implements AccountServiceInterface
{
	public const string ROUTE_STATE        = 'oz:2fa.state';
	public const string ROUTE_TOTP_START   = 'oz:2fa.totp.start';
	public const string ROUTE_TOTP_CONFIRM = 'oz:2fa.totp.confirm';
	public const string ROUTE_OFF          = 'oz:2fa.off';

	public const string FIELD_CODE = 'code';
	public const string FIELD_PASS = 'pass';

	/** Where a secret waits for its first code, in the user's data store. */
	private const string PENDING_SECRET = '2fa.totp_pending';

	/** How many wrong codes it has taken. */
	private const string PENDING_TRIES = '2fa.totp_pending_tries';

	#[Override]
	public static function registerRoutes(Router $router): void
	{
		$router->group('/2fa', static function (Router $router): void {
			$router->get('', static fn (RouteInfo $ri) => new self($ri)->state($ri))
				->name(self::ROUTE_STATE);

			$router->post('/totp/start', static fn (RouteInfo $ri) => new self($ri)->start($ri))
				->name(self::ROUTE_TOTP_START);

			$router->post('/totp/confirm', static fn (RouteInfo $ri) => new self($ri)->confirm($ri))
				->name(self::ROUTE_TOTP_CONFIRM)
				->form(self::codeForm(...));

			$router->post('/off', static fn (RouteInfo $ri) => new self($ri)->off($ri))
				->name(self::ROUTE_OFF)
				->form(self::passForm(...));
		});
	}

	public static function codeForm(): Form
	{
		$form = new Form();
		$form->field(self::FIELD_CODE)
			->label('OZ_2FA_FIELD_CODE')
			->type(new TypeString(1, 16))
			->required();

		return $form;
	}

	public static function passForm(): Form
	{
		$form = new Form();
		$form->field(self::FIELD_PASS)
			->label('OZ_2FA_FIELD_PASS')
			->required();

		return $form;
	}

	#[Override]
	public static function apiDoc(ApiDoc $doc): void
	{
		$tag = $doc->addTag('Auth', 'Authentication endpoints.');

		foreach (
			[
				[self::ROUTE_STATE, 'GET', 'Two-step sign-in', 'Whether it is on, and how.'],
				[self::ROUTE_TOTP_START, 'POST', 'Start an authenticator app', 'A new secret and its otpauth address.'],
				[self::ROUTE_TOTP_CONFIRM, 'POST', 'Confirm an authenticator app', 'A code from the app turns it on.'],
				[self::ROUTE_OFF, 'POST', 'Turn two-step sign-in off', 'Asks for the password.'],
			] as [$route, $method, $summary, $description]
		) {
			$doc->addOperationFromRoute($route, $method, $summary, [$doc->success([])], [
				'tags'        => [$tag->name],
				'operationId' => 'Auth.' . \str_replace(['oz:', '.'], ['', '_'], $route),
				'description' => $description,
			]);
		}
	}

	private function state(RouteInfo $ri): Response
	{
		$store = $ri->getContext()->auth()->user()->getAuthUserDataStore();

		$this->json()->setDone()->setData([
			'enabled' => $store->has2FAEnabled(),
			'method'  => $store->has2FAEnabled() ? $store->get2FAMethod() : null,
			// A setup started and not yet confirmed: a page drawing it knows whether to.
			'pending' => !$store->has2FAEnabled() && null !== $store->get(self::PENDING_SECRET),
		]);

		return $this->respond();
	}

	private function start(RouteInfo $ri): Response
	{
		$user   = $ri->getContext()->auth()->user();
		$secret = TOTP::generateSecret();

		$store = $user->getAuthUserDataStore()
			->set(self::PENDING_SECRET, $secret)
			->set(self::PENDING_TRIES, 0);

		$this->keep($user, $store);

		/** @var int $digits */
		$digits = Settings::get('oz.auth.2fa', 'OZ_2FA_TOTP_DIGITS');

		/** @var int $step */
		$step = Settings::get('oz.auth.2fa', 'OZ_2FA_TOTP_STEP');

		$this->json()->setDone()->setData([
			'secret' => $secret,
			'uri'    => TOTP::buildUri(
				(string) Settings::get('oz.auth.2fa', 'OZ_2FA_TOTP_ISSUER'),
				self::accountName($user),
				$secret,
				$digits,
				$step
			),
		]);

		return $this->respond();
	}

	private function confirm(RouteInfo $ri): Response
	{
		$user   = $ri->getContext()->auth()->user();
		$store  = $user->getAuthUserDataStore();
		$secret = $store->get(self::PENDING_SECRET);

		if (!\is_string($secret) || '' === $secret) {
			throw new InvalidFormException('OZ_2FA_SETUP_NOT_STARTED', ['field' => self::FIELD_CODE]);
		}

		/** @var int $window */
		$window = Settings::get('oz.auth.2fa', 'OZ_2FA_TOTP_WINDOW');

		/** @var int $digits */
		$digits = Settings::get('oz.auth.2fa', 'OZ_2FA_TOTP_DIGITS');

		/** @var int $step */
		$step = Settings::get('oz.auth.2fa', 'OZ_2FA_TOTP_STEP');

		$code = (string) $ri->getCleanFormField(self::FIELD_CODE);

		if (!TOTP::verify($secret, $code, 0, $window, $digits, $step)) {
			$tries = (int) $store->get(self::PENDING_TRIES) + 1;

			if ($tries >= (int) Settings::get('oz.auth.2fa', 'OZ_2FA_CODE_TRY_MAX')) {
				$this->keep($user, $store->remove(self::PENDING_SECRET)->remove(self::PENDING_TRIES));

				throw new InvalidFormException('OZ_2FA_SETUP_TOO_MANY_TRIES', ['field' => self::FIELD_CODE]);
			}

			$this->keep($user, $store->set(self::PENDING_TRIES, $tries));

			throw new InvalidFormException('OZ_2FA_CODE_INVALID', ['field' => self::FIELD_CODE]);
		}

		$store->set2FAEnabled()
			->set2FAMethod(TotpChannel::getName())
			->set2FATotpSecret($secret)
			->remove(self::PENDING_SECRET)
			->remove(self::PENDING_TRIES);

		$this->keep($user, $store);

		$this->json()->setDone('OZ_2FA_ON');

		return $this->respond();
	}

	private function off(RouteInfo $ri): Response
	{
		$user = $ri->getContext()->auth()->user();

		$known = $user->getAuthPassword();

		// An auth user with no password sets one before turning two-step sign-in off.
		if (null === $known || !Password::verify((string) $ri->getCleanFormField(self::FIELD_PASS), $known)) {
			throw new InvalidFormException('OZ_FIELD_PASS_INVALID', ['field' => self::FIELD_PASS]);
		}

		$store = $user->getAuthUserDataStore()
			->set2FAEnabled(false)
			->set2FAMethod(null)
			->set2FATotpSecret(null);

		$this->keep($user, $store);

		$this->json()->setDone('OZ_2FA_OFF');

		return $this->respond();
	}

	/**
	 * What an authenticator app lists the account as: the identifier the user signs in with, the
	 * first one they have, never assuming which kind it is.
	 */
	private static function accountName(AuthUserInterface $user): string
	{
		foreach ($user->getAuthIdentifiers() as $value) {
			if (\is_string($value) && '' !== $value) {
				return $value;
			}
		}

		return $user->getAuthIdentifier();
	}

	private function keep(AuthUserInterface $user, AuthUserDataStore $store): void
	{
		$user->setAuthUserDataStore($store)->save();
	}
}
