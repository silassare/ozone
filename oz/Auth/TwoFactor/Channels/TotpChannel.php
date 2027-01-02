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

namespace OZONE\Core\Auth\TwoFactor\Channels;

use Override;
use OZONE\Core\App\Settings;
use OZONE\Core\Auth\AuthUsers;
use OZONE\Core\Auth\Interfaces\AuthUserInterface;
use OZONE\Core\Auth\TwoFactor\TOTP;
use OZONE\Core\Auth\TwoFactor\TwoFactorChannelInterface;
use OZONE\Core\Stores\StateRegistry;
use OZONE\Core\Utils\Hasher;
use SensitiveParameter;

/**
 * Class TotpChannel.
 *
 * Verifies the 2FA code locally via TOTP (RFC 6238) using the user's stored TOTP secret.
 * Available when the user has a non-empty TOTP secret in their data store.
 * No code is delivered — the user reads it from their authenticator app.
 */
final class TotpChannel implements TwoFactorChannelInterface
{
	/** The state store remembering the codes used, for as long as each would still be valid. */
	public const string USED_CODES_NAMESPACE = 'oz:auth:2fa:codes';

	/**
	 * Takes a code of the user's authenticator app: true the first time a valid one is given, false
	 * for a wrong one and for one already used.
	 *
	 * A code stays valid for its time step and those of the window (`OZ_2FA_TOTP_WINDOW`), a minute
	 * and a half by default, and somebody who saw it typed would sign in with it too. So each is
	 * taken once, counted in one atomic step: of two requests holding the same code, one gets it.
	 *
	 * @param string $secret base32-encoded secret the app was given
	 */
	public static function useCode(
		AuthUserInterface $user,
		#[SensitiveParameter]
		string $secret,
		#[SensitiveParameter]
		string $code
	): bool {
		/** @var int $window */
		$window = Settings::get('oz.auth.2fa', 'OZ_2FA_TOTP_WINDOW');

		/** @var int $digits */
		$digits = Settings::get('oz.auth.2fa', 'OZ_2FA_TOTP_DIGITS');

		/** @var int $step */
		$step = Settings::get('oz.auth.2fa', 'OZ_2FA_TOTP_STEP');

		$matched = TOTP::matchingStep($secret, $code, 0, $window, $digits, $step);

		if (null === $matched) {
			return false;
		}

		// The secret is part of it: an app set up again has other codes for the same step.
		$key = Hasher::hash32(AuthUsers::ref($user) . '|' . $secret . '|' . $matched);

		// Remembered one step longer than the code can be valid.
		return 1 === (int) StateRegistry::store(self::USED_CODES_NAMESPACE)->count($key, 1, (2 * $window + 2) * $step);
	}

	#[Override]
	public static function getName(): string
	{
		return 'totp';
	}

	#[Override]
	public function isAvailableFor(AuthUserInterface $user): bool
	{
		return !empty($user->getAuthUserDataStore()->get2FATotpSecret());
	}
}
