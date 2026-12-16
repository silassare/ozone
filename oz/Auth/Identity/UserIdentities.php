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

namespace OZONE\Core\Auth\Identity;

use OZONE\Core\App\Context;
use OZONE\Core\App\Keys;
use OZONE\Core\App\Settings;
use OZONE\Core\Auth\AuthUsers;
use OZONE\Core\Auth\Identity\Enums\IdentityAccountMode;
use OZONE\Core\Auth\Identity\Enums\IdentityMatching;
use OZONE\Core\Auth\Identity\Events\IdentityLinked;
use OZONE\Core\Auth\Identity\Events\IdentityUnlinked;
use OZONE\Core\Auth\Interfaces\AuthUserInterface;
use OZONE\Core\Auth\Providers\EmailOwnershipVerificationProvider;
use OZONE\Core\Auth\VerificationPolicy;
use OZONE\Core\Crypt\Base64Url;
use OZONE\Core\Db\OZUserIdentitiesQuery;
use OZONE\Core\Db\OZUserIdentity;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Exceptions\NotFoundException;
use OZONE\Core\Exceptions\RuntimeException;
use Throwable;

/**
 * The external identities linked to accounts (`oz_user_identities`), and what an identity no account
 * holds yet does, per auth user type (`oz.auth.identity`).
 *
 * An identity belongs to one account at most: linking it to another is refused while it is linked.
 * An account keeps a way in: unlinking its last one, with no password and no passkey, is refused
 * ({@see AuthUsers::waysIn()}).
 */
final class UserIdentities
{
	public const string SETTINGS = 'oz.auth.identity';

	/** The entry of a per-type setting a type with no entry of its own falls back to. */
	public const string ANY_USER_TYPE = VerificationPolicy::ANY_USER_TYPE;

	/** What signs a pending identity's token, beside the application's secret. */
	private const string PENDING_PURPOSE = 'oz.auth.identity.pending';

	public static function find(string $provider, string $subject): ?OZUserIdentity
	{
		return new OZUserIdentitiesQuery()
			->whereProviderIs($provider)
			->whereSubjectIs($subject)
			->find()
			->fetchClass();
	}

	/**
	 * A user's identities, the oldest first.
	 *
	 * @return list<OZUserIdentity>
	 */
	public static function of(AuthUserInterface $user): array
	{
		$all = new OZUserIdentitiesQuery()
			->whereOwnerTypeIs($user->getAuthUserType())
			->whereOwnerIdIs($user->getAuthIdentifier())
			->find()
			->fetchAllClass();

		\usort($all, static fn (OZUserIdentity $a, OZUserIdentity $b): int => (int) $a->getID() <=> (int) $b->getID());

		return $all;
	}

	/**
	 * The account an identity is linked to, when it still exists.
	 */
	public static function ownerOf(OZUserIdentity $identity): ?AuthUserInterface
	{
		return AuthUsers::identify($identity->getOwnerType(), $identity->getOwnerID());
	}

	/**
	 * Links an identity to an account; linking it again to the same account only notes it was used.
	 *
	 * @throws ForbiddenException when the identity is linked to another account
	 */
	public static function link(Context $context, AuthUserInterface $user, IdentityClaims $claims): OZUserIdentity
	{
		$identity = self::find($claims->provider, $claims->subject);

		if (null !== $identity) {
			if (
				$identity->getOwnerType() !== $user->getAuthUserType()
				|| $identity->getOwnerID() !== $user->getAuthIdentifier()
			) {
				throw new ForbiddenException('OZ_IDENTITY_LINKED_ELSEWHERE');
			}

			return self::used($identity);
		}

		$identity = new OZUserIdentity()
			->setOwnerType($user->getAuthUserType())
			->setOwnerID($user->getAuthIdentifier())
			->setProvider($claims->provider)
			->setSubject($claims->subject)
			->setEmail($claims->email)
			->setLastUsedAT((string) \time());

		$identity->save();

		new IdentityLinked($context, $user, $claims->provider, $claims->subject)->dispatch();

		return $identity;
	}

	/**
	 * Notes an identity just signed its owner in.
	 */
	public static function used(OZUserIdentity $identity): OZUserIdentity
	{
		$identity->setLastUsedAT((string) \time())->save();

		return $identity;
	}

	/**
	 * Unlinks one of a user's identities, by its id.
	 *
	 * @throws NotFoundException  when the user has no identity of that id
	 * @throws ForbiddenException when it is the user's last way in
	 */
	public static function unlink(Context $context, AuthUserInterface $user, string $id): void
	{
		foreach (self::of($user) as $identity) {
			if ((string) $identity->getID() !== $id) {
				continue;
			}

			if (AuthUsers::waysIn($user) <= 1) {
				throw new ForbiddenException('OZ_AUTH_LAST_WAY_IN');
			}

			$identity->selfDelete();

			new IdentityUnlinked($context, $user, $identity->getProvider(), $identity->getSubject())->dispatch();

			return;
		}

		throw new NotFoundException('OZ_IDENTITY_UNKNOWN');
	}

	/**
	 * What an identity no account holds does for a user type (`OZ_IDENTITY_ACCOUNTS`). `create` is
	 * refused for a type a visitor may not sign up as (`OZ_AUTH_USER_SIGN_UP_TYPES`), so no account
	 * of a staff type is ever made this way.
	 */
	public static function accountMode(string $user_type): IdentityAccountMode
	{
		$value = self::rule('OZ_IDENTITY_ACCOUNTS', $user_type, IdentityAccountMode::LINK->value);
		$mode  = IdentityAccountMode::tryFrom($value) ?? throw self::badSetting('OZ_IDENTITY_ACCOUNTS', $user_type, $value);

		if (
			IdentityAccountMode::CREATE === $mode
			&& !\in_array($user_type, (array) Settings::get('oz.auth.users', 'OZ_AUTH_USER_SIGN_UP_TYPES', []), true)
		) {
			throw new RuntimeException(\sprintf(
				'Auth user type "%s" may not create accounts from an external identity: it is not in OZ_AUTH_USER_SIGN_UP_TYPES.',
				$user_type
			))->suspectConfig(self::SETTINGS, 'OZ_IDENTITY_ACCOUNTS');
		}

		return $mode;
	}

	/**
	 * What an identity no account holds does when an account of the type has its email address
	 * (`OZ_IDENTITY_MATCHING`). `verified_email` is refused for a type whose sign-up does not prove
	 * the email address, and the email address alone (`OZ_SIGNUP_VERIFICATION`): only then was an
	 * account's address proven when it was made.
	 */
	public static function matching(string $user_type): IdentityMatching
	{
		$value    = self::rule('OZ_IDENTITY_MATCHING', $user_type, IdentityMatching::NEVER->value);
		$matching = IdentityMatching::tryFrom($value) ?? throw self::badSetting('OZ_IDENTITY_MATCHING', $user_type, $value);

		if (
			IdentityMatching::VERIFIED_EMAIL === $matching
			&& [EmailOwnershipVerificationProvider::NAME] !== VerificationPolicy::providersFor(VerificationPolicy::SIGN_UP, $user_type)
		) {
			throw new RuntimeException(\sprintf(
				'Auth user type "%s" may not match external identities by email address: its sign-up does not prove the email address alone (OZ_SIGNUP_VERIFICATION).',
				$user_type
			))->suspectConfig(self::SETTINGS, 'OZ_IDENTITY_MATCHING');
		}

		return $matching;
	}

	/**
	 * Every user type's rules, read: what a project's doctor checks, and refuses as the flows would.
	 *
	 * @return list<string> the user types checked
	 */
	public static function checkSettings(): array
	{
		$types = [];

		foreach (['OZ_IDENTITY_ACCOUNTS', 'OZ_IDENTITY_MATCHING'] as $key) {
			foreach (\array_keys((array) Settings::get(self::SETTINGS, $key, [])) as $type) {
				if (self::ANY_USER_TYPE !== $type) {
					$types[(string) $type] = true;
				}
			}
		}

		foreach (\array_keys(Settings::load('oz.auth.users.repositories')) as $type) {
			$types[(string) $type] = true;
		}

		foreach (\array_keys($types) as $type) {
			self::accountMode($type);
			self::matching($type);
		}

		return \array_keys($types);
	}

	/**
	 * A token a browser holds for an identity it brought back that matched an account it must prove
	 * is its own: the identity, the account, and an expiry, signed with the application's secret. Kept
	 * by the browser and not the session, since signing in to the account starts a new session.
	 */
	public static function pendingToken(IdentityClaims $claims, AuthUserInterface $holder, int $lifetime): string
	{
		$json = (string) \json_encode([
			'provider' => $claims->provider,
			'claims'   => $claims->toClaims(),
			'holder'   => AuthUsers::selector($holder),
			'exp'      => \time() + $lifetime,
		], \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);

		return Base64Url::encode($json) . '.' . Base64Url::encode(self::mac($json));
	}

	/**
	 * The identity of a token {@see self::pendingToken()} made, when it is this application's, still
	 * good, and made for the account given.
	 */
	public static function readPendingToken(string $token, AuthUserInterface $user): ?IdentityClaims
	{
		$parts = \explode('.', $token);
		$json  = 2 === \count($parts) ? Base64Url::decode($parts[0]) : null;
		$mac   = 2 === \count($parts) ? Base64Url::decode($parts[1]) : null;

		if (null === $json || null === $mac || !\hash_equals(self::mac($json), $mac)) {
			return null;
		}

		try {
			$data = \json_decode($json, true, 8, \JSON_THROW_ON_ERROR);
		} catch (Throwable) {
			return null;
		}

		if (
			!\is_array($data)
			|| !\is_int($data['exp'] ?? null) || $data['exp'] < \time()
			|| !\is_string($data['provider'] ?? null)
			|| !\is_array($data['claims'] ?? null)
			|| AuthUsers::selector($user) !== ($data['holder'] ?? null)
		) {
			return null;
		}

		try {
			return IdentityClaims::fromClaims($data['provider'], $data['claims']);
		} catch (Throwable) {
			return null;
		}
	}

	private static function mac(string $json): string
	{
		return \hash_hmac('sha256', self::PENDING_PURPOSE . '|' . $json, Keys::secret(), true);
	}

	/**
	 * A per-type setting's value for a type: its own entry, else the `*` one, else the default.
	 */
	private static function rule(string $key, string $user_type, string $default): string
	{
		$rules = (array) Settings::get(self::SETTINGS, $key, []);
		$value = $rules[$user_type] ?? $rules[self::ANY_USER_TYPE] ?? $default;

		return \is_string($value) ? $value : '';
	}

	private static function badSetting(string $key, string $user_type, string $value): RuntimeException
	{
		return new RuntimeException(\sprintf(
			'"%s" is not a value of %s, for auth user type "%s".',
			$value,
			$key,
			$user_type
		))->suspectConfig(self::SETTINGS, $key);
	}
}
