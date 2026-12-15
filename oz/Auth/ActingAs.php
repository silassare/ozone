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

namespace OZONE\Core\Auth;

use InvalidArgumentException;
use OZONE\Core\App\Context;
use OZONE\Core\App\Settings;
use OZONE\Core\Auth\Enums\AuthorizationState;
use OZONE\Core\Auth\Events\ActingAsGranted;
use OZONE\Core\Auth\Interfaces\ActingAsAuthenticationMethodInterface;
use OZONE\Core\Auth\Interfaces\AuthenticationMethodStatefulInterface;
use OZONE\Core\Auth\Interfaces\AuthUserInterface;
use OZONE\Core\Auth\Providers\ActingAsAuthorizationProvider;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Http\CorsPolicy;

/**
 * Class ActingAs.
 *
 * Grants an authentication as a user ({@see Methods\ActingAsAuth}), for a preview of what that user
 * sees: OZone gives the grant and checks it; who may grant it, and the route that does, are the
 * caller's.
 *
 * Granted from a signed-in session only, which it is bound to: it ends when that session does or
 * signs out. Never from an authentication that is itself acting as someone, nor from a token.
 */
final class ActingAs
{
	/**
	 * Grants the request's signed-in user an authentication as another user.
	 *
	 * @param Context           $context  the request granting it, signed in by its session
	 * @param AuthUserInterface $user     the user acted as
	 * @param string            $origin   the origin it is accepted from (`scheme://host[:port]`)
	 * @param null|int          $lifetime seconds, at most `OZ_AUTH_ACTING_AS_LIFETIME`, which is
	 *                                    also the default
	 *
	 * @return array{token: string, header: string, ref: string, expire_at: int} the token is the
	 *                                                                          secret: given to the
	 *                                                                          caller once, never kept
	 *
	 * @throws ForbiddenException       when the request is not signed in by its session
	 * @throws InvalidArgumentException when the origin or the lifetime is not one
	 */
	public static function grant(Context $context, AuthUserInterface $user, string $origin, ?int $lifetime = null): array
	{
		$method = $context->hasAuthenticatedUser() ? $context->auth() : null;

		if (
			!$method instanceof AuthenticationMethodStatefulInterface
			|| $method instanceof ActingAsAuthenticationMethodInterface
			|| $method->isScoped()
		) {
			throw new ForbiddenException('OZ_AUTH_NOT_AUTHORIZED', [
				'_reason' => 'An acting-as authentication is granted from a signed-in session only.',
			]);
		}

		$normalized = CorsPolicy::normalize($origin);

		if (null === $normalized || $normalized !== $origin) {
			throw new InvalidArgumentException(\sprintf('"%s" is not an origin (scheme://host[:port]).', $origin));
		}

		$max      = self::maxLifetime();
		$lifetime ??= $max;

		if ($lifetime <= 0 || $lifetime > $max) {
			throw new InvalidArgumentException(\sprintf('An acting-as authentication lasts 1 to %d seconds.', $max));
		}

		$granted_by = $method->user();
		$provider   = new ActingAsAuthorizationProvider($context, $user, [
			ActingAsAuthorizationProvider::PAYLOAD_GRANTED_BY_TYPE => $granted_by->getAuthUserType(),
			ActingAsAuthorizationProvider::PAYLOAD_GRANTED_BY_ID   => $granted_by->getAuthIdentifier(),
			ActingAsAuthorizationProvider::PAYLOAD_SESSION         => $method->stateID(),
			ActingAsAuthorizationProvider::PAYLOAD_ORIGIN          => $origin,
		]);

		$provider->getScope()
			->setLifetime($lifetime)
			->setLabel('Acting as a user');

		$provider->generate($user);

		$credentials = $provider->getCredentials();
		$ref         = $credentials->getReference();
		$auth        = Auth::getRequired($ref);

		// Granted as it is made: there is no code to answer, the signed-in session is the proof.
		$auth->setState(AuthorizationState::AUTHORIZED->value)->save();

		$expire_at = (int) $auth->getExpireAT();

		new ActingAsGranted(
			$context,
			AuthUsers::selector($granted_by),
			AuthUsers::selector($user),
			$origin,
			$expire_at,
			$ref
		)->dispatch();

		return [
			'token'     => $credentials->getToken(),
			'header'    => Methods\ActingAsAuth::headerName(),
			'ref'       => $ref,
			'expire_at' => $expire_at,
		];
	}

	/**
	 * The longest an acting-as authentication lasts, in seconds.
	 */
	public static function maxLifetime(): int
	{
		return (int) Settings::get('oz.auth', 'OZ_AUTH_ACTING_AS_LIFETIME');
	}
}
