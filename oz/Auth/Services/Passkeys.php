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

use Gobl\DBAL\Types\TypeString;
use Override;
use OZONE\Core\Auth\AuthUsers;
use OZONE\Core\Auth\Interfaces\AccountServiceInterface;
use PHPUtils\Store\Map;
use OZONE\Core\App\Service;
use OZONE\Core\App\Settings;
use OZONE\Core\Auth\Passkeys\PasskeyCeremony;
use Gobl\DBAL\Types\TypeMap;
use OZONE\Core\Db\OZPasskey;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Exceptions\NotFoundException;
use OZONE\Core\Forms\Form;
use OZONE\Core\Http\Response;
use OZONE\Core\REST\ApiDoc;
use OZONE\Core\Router\Rates\IPRateLimit;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;
use OZONE\Core\Sessions\UserAgentLabel;

/**
 * Passkeys: made and removed by the signed-in user, and signing a user in
 * ({@see PasskeyCeremony}).
 *
 * Each ceremony is two calls: its options, which hold a challenge the session keeps, then the
 * credential the browser made or signed with them. Signing in with a passkey goes through what a
 * password sign-in goes through once the user is known ({@see \OZONE\Core\Auth\AuthUsers::logUserIn()}),
 * two-step sign-in included, and is limited per address as the password's is.
 */
final class Passkeys extends Service implements AccountServiceInterface
{
	public const string ROUTE_LIST             = 'oz:passkeys.list';
	public const string ROUTE_REGISTER_OPTIONS = 'oz:passkeys.register.options';
	public const string ROUTE_REGISTER         = 'oz:passkeys.register';
	public const string ROUTE_DELETE           = 'oz:passkeys.delete';
	public const string ROUTE_SIGN_IN_OPTIONS  = 'oz:passkeys.sign-in.options';
	public const string ROUTE_SIGN_IN          = 'oz:passkeys.sign-in';

	public const string FIELD_CREDENTIAL = 'credential';
	public const string FIELD_NAME       = 'name';

	#[Override]
	public static function registerRoutes(Router $router): void
	{
		$router->group('/passkeys', static function (Router $router): void {
			$router->get('', static fn (RouteInfo $ri) => new self($ri)->list($ri))
				->name(self::ROUTE_LIST);

			$router->post('/register/options', static fn (RouteInfo $ri) => new self($ri)->registerOptions($ri))
				->name(self::ROUTE_REGISTER_OPTIONS);

			$router->post('/register', static fn (RouteInfo $ri) => new self($ri)->register($ri))
				->name(self::ROUTE_REGISTER)
				->form(self::registerForm(...));

			$router->post('/:id/delete', static fn (RouteInfo $ri) => new self($ri)->delete($ri))
				->name(self::ROUTE_DELETE)
				->param('id', '\d+');

			$limit = static fn (RouteInfo $ri) => new IPRateLimit(
				$ri,
				(int) Settings::get('oz.auth', 'OZ_AUTH_LOGIN_IP_RATE'),
				(int) Settings::get('oz.auth', 'OZ_AUTH_LOGIN_IP_INTERVAL')
			);

			$router->post('/sign-in/options', static fn (RouteInfo $ri) => new self($ri)->signInOptions($ri))
				->name(self::ROUTE_SIGN_IN_OPTIONS)
				->rateLimit($limit);

			$router->post('/sign-in', static fn (RouteInfo $ri) => new self($ri)->signIn($ri))
				->name(self::ROUTE_SIGN_IN)
				->form(self::credentialForm(...))
				->rateLimit($limit);
		});
	}

	public static function credentialForm(): Form
	{
		$form = new Form();
		$form->field(self::FIELD_CREDENTIAL)
			->type(new TypeMap())
			->required();

		return $form;
	}

	public static function registerForm(): Form
	{
		$form = self::credentialForm();
		$form->field(self::FIELD_NAME)
			->label('OZ_PASSKEY_FIELD_NAME')
			->type(new TypeString(1, 60)->nullable());

		return $form;
	}

	#[Override]
	public static function apiDoc(ApiDoc $doc): void
	{
		$tag = $doc->addTag('Auth', 'Authentication endpoints.');

		foreach (
			[
				[self::ROUTE_LIST, 'GET', 'My passkeys', 'The signed-in user\'s passkeys.'],
				[self::ROUTE_REGISTER_OPTIONS, 'POST', 'Passkey options', 'What credentials.create() is given.'],
				[self::ROUTE_REGISTER, 'POST', 'Add a passkey', 'Checks and keeps the credential the browser made.'],
				[self::ROUTE_DELETE, 'POST', 'Remove a passkey', 'One of the signed-in user\'s passkeys.'],
				[self::ROUTE_SIGN_IN_OPTIONS, 'POST', 'Passkey sign-in options', 'What credentials.get() is given.'],
				[self::ROUTE_SIGN_IN, 'POST', 'Sign in with a passkey', 'Checks its signature, signs its owner in.'],
			] as [$route, $method, $summary, $description]
		) {
			$doc->addOperationFromRoute($route, $method, $summary, [$doc->success([])], [
				'tags'        => [$tag->name],
				'operationId' => 'Auth.' . \str_replace(['oz:', '.', '-'], ['', '_', '_'], $route),
				'description' => $description,
			]);
		}
	}

	private function list(RouteInfo $ri): Response
	{
		$items = \array_map(
			static fn (OZPasskey $passkey): array => [
				'id'           => (string) $passkey->getID(),
				'name'         => $passkey->getName(),
				// What it was made on, for one with no name: "Chrome on Android".
				...UserAgentLabel::of($passkey->getUserAgent()),
				'created_at'   => $passkey->getCreatedAT(),
				'last_used_at' => $passkey->getLastUsedAT(),
			],
			PasskeyCeremony::of($ri->getContext()->auth()->user())
		);

		$this->json()->setDone()->setData(['items' => $items]);

		return $this->respond();
	}

	private function registerOptions(RouteInfo $ri): Response
	{
		$context = $ri->getContext();

		$this->json()->setDone()->setData(PasskeyCeremony::registrationOptions($context, $context->auth()->user()));

		return $this->respond();
	}

	private function register(RouteInfo $ri): Response
	{
		$context = $ri->getContext();

		$name = $ri->getCleanFormField(self::FIELD_NAME);

		PasskeyCeremony::register(
			$context,
			$context->auth()->user(),
			self::credential($ri),
			\is_string($name) && '' !== $name ? $name : null
		);

		$this->json()->setDone('OZ_PASSKEY_ADDED');

		return $this->respond();
	}

	private function delete(RouteInfo $ri): Response
	{
		$id = (string) $ri->param('id');

		$user = $ri->getContext()->auth()->user();

		foreach (PasskeyCeremony::of($user) as $passkey) {
			if ((string) $passkey->getID() === $id) {
				if ($passkey->isValid() && AuthUsers::waysIn($user) <= 1) {
					throw new ForbiddenException('OZ_AUTH_LAST_WAY_IN');
				}

				$passkey->selfDelete();

				$this->json()->setDone('OZ_PASSKEY_REMOVED');

				return $this->respond();
			}
		}

		throw new NotFoundException('OZ_PASSKEY_UNKNOWN');
	}

	private function signInOptions(RouteInfo $ri): Response
	{
		$this->json()->setDone()->setData(PasskeyCeremony::signInOptions($ri->getContext()));

		return $this->respond();
	}

	private function signIn(RouteInfo $ri): Response
	{
		$context = $ri->getContext();
		$users   = $context->getAuthUsers();

		$users->logUserOut();

		$user = PasskeyCeremony::signIn($context, self::credential($ri));

		$users->logUserIn($user);

		$this->json()->setDone('OZ_USER_SIGN_IN_DONE')->setData($user);

		return $this->respond();
	}

	/**
	 * @return array<array-key, mixed>
	 */
	private static function credential(RouteInfo $ri): array
	{
		// A map field is cleaned into a map: the credential is its data.
		$credential = $ri->getCleanFormField(self::FIELD_CREDENTIAL);
		$credential = $credential instanceof Map ? $credential->getData() : null;

		if (!\is_array($credential)) {
			throw PasskeyCeremony::refused();
		}

		return $credential;
	}
}
