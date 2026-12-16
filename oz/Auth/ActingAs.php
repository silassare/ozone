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
use OZONE\Core\Access\AccessRights;
use OZONE\Core\Access\AtomicActionsRegistry;
use OZONE\Core\Access\RoleRights;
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
use OZONE\Core\Roles\Enums\RoleCheckMode;
use OZONE\Core\Roles\Roles;
use OZONE\Core\Roles\RolesUtils;

/**
 * Class ActingAs.
 *
 * Grants an authentication as a user ({@see Methods\ActingAsAuth}), for a preview of what that user
 * sees: OZone gives the grant and checks it; who may grant it, and the route that does, are the
 * caller's.
 *
 * Granted from a signed-in session only, which it is bound to: it ends when that session does or
 * signs out. Never from an authentication that is itself acting as someone, nor from a token. And
 * never as someone with more power than the granter ({@see self::mayActAs()}), whoever calls it.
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
	 * @throws ForbiddenException       when the request is not signed in by its session, or the user
	 *                                  has more power than the one signed in
	 *                                  ({@see self::mayActAs()})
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
		$refusal    = self::refusalOf($granted_by, $user);

		if (null !== $refusal) {
			throw new ForbiddenException('OZ_AUTH_ACTING_AS_MORE_POWER', ['_reason' => $refusal]);
		}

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
	 * Whether a user may act as another: never as someone with more power. A super admin only by a
	 * super admin; every right the other holds (their own, their roles', each registered action they
	 * may do) already allowed to the one acting; and every role they hold one the one acting holds,
	 * or lighter than one they hold (by the roles' weights), as a role one may hand out.
	 *
	 * Read as they are stored, whatever the request's authentication: the question is about the two
	 * users, not about what the current request may do.
	 */
	public static function mayActAs(AuthUserInterface $by, AuthUserInterface $as): bool
	{
		return null === self::refusalOf($by, $as);
	}

	/**
	 * The longest an acting-as authentication lasts, in seconds.
	 */
	public static function maxLifetime(): int
	{
		return (int) Settings::get('oz.auth', 'OZ_AUTH_ACTING_AS_LIFETIME');
	}

	/**
	 * Why a user may not act as another ({@see self::mayActAs()}), as a sentence, null when they may:
	 * the reason a refused grant carries.
	 */
	public static function refusalOf(AuthUserInterface $by, AuthUserInterface $as): ?string
	{
		$super = RolesUtils::superAdmin();

		if (
			Roles::hasRole($as, $super, true, RoleCheckMode::READ)
			&& !Roles::hasRole($by, $super, true, RoleCheckMode::READ)
		) {
			return 'The user is a super admin, and the one acting as them is not.';
		}

		$held = [];

		foreach (RolesUtils::roles($by) as $entry) {
			$held[] = $entry->getRole();
		}

		foreach (RolesUtils::roles($as) as $entry) {
			$role = $entry->getRole();
			$ok   = false;

			foreach ($held as $mine) {
				if (RolesUtils::is($mine, $role) || RolesUtils::gt($mine, $role)) {
					$ok = true;

					break;
				}
			}

			if (!$ok) {
				return \sprintf(
					'The user holds the role "%s", which the one acting as them neither holds nor outweighs.',
					$role->value
				);
			}
		}

		$theirs = AccessRights::of($as);
		$mine   = AccessRights::of($by);

		foreach (self::rightsToCompare($as) as $action) {
			if ($theirs->can($action) && !$mine->can($action)) {
				return \sprintf('The user holds the right "%s", which the one acting as them does not.', $action);
			}
		}

		return null;
	}

	/**
	 * Every action a user's rights may name: those their own rights and their roles' set, wildcards
	 * included, and every registered one.
	 *
	 * @return list<string>
	 */
	private static function rightsToCompare(AuthUserInterface $user): array
	{
		$actions = \array_keys(AtomicActionsRegistry::getAll());

		foreach ([$user->getAuthUserDataStore()->getAuthUserAccessRights()->toArray(), RoleRights::of($user)] as $set) {
			foreach ($set as $action => $allowed) {
				if ($allowed) {
					$actions[] = (string) $action;
				}
			}
		}

		return \array_values(\array_unique($actions));
	}
}
