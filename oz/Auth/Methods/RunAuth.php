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

namespace OZONE\Core\Auth\Methods;

use InvalidArgumentException;
use Override;
use OZONE\Core\Access\AccessRights;
use OZONE\Core\Access\Interfaces\AccessRightsInterface;
use OZONE\Core\App\Context;
use OZONE\Core\Auth\ActingAs;
use OZONE\Core\Auth\AuthUsers;
use OZONE\Core\Auth\Interfaces\AuthenticationMethodInterface;
use OZONE\Core\Auth\Interfaces\AuthUserInterface;
use OZONE\Core\Auth\RunAuthUser;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Router\RouteInfo;

/**
 * Class RunAuth.
 *
 * Who a run is, where there is no request to authenticate: an automation, a job in a worker. Never
 * read from a request, in no method list; built by {@see self::of()} and put in force by
 * {@see Context::runAs()}. Not stateful: no session, no cookie, no row, and no
 * sign-in event.
 *
 * Scoped: what it may do is capped by the rights it was declared with, and the user's roles grant
 * nothing through a role check. A run as no person is a {@see RunAuthUser}, holding exactly those
 * rights; a run as a person holds that person's rights, capped by them.
 *
 * Kept for later as a payload ({@see self::toPayload()}), rebuilt and checked again when the run
 * starts ({@see self::fromPayload()}).
 */
final class RunAuth implements AuthenticationMethodInterface
{
	/**
	 * @param list<string> $rights
	 */
	private function __construct(
		private readonly AuthUserInterface $user,
		private readonly array $rights,
		private readonly string $label
	) {}

	/**
	 * A run as a user, capped by the rights it is declared with.
	 *
	 * @param AuthUserInterface $user   a person, or a {@see RunAuthUser} for a run as no one
	 * @param list<string>      $rights the actions the run may do, at most
	 * @param string            $label  what runs: an automation's name, a job's; a {@see RunAuthUser}'s
	 *                                  name when it runs as no one
	 *
	 * @throws ForbiddenException       when the user is not a valid one
	 * @throws InvalidArgumentException when the label is empty, or a right is no action name
	 */
	public static function of(AuthUserInterface $user, array $rights, string $label): self
	{
		if ('' === \trim($label)) {
			throw new InvalidArgumentException('A run is labelled.');
		}

		foreach ($rights as $right) {
			if (!\is_string($right) || '' === \trim($right)) {
				throw new InvalidArgumentException('A run\'s right is an action name.');
			}
		}

		if (!$user->isAuthUserValid()) {
			throw new ForbiddenException('OZ_AUTH_USER_UNVERIFIED', [
				'_reason' => 'A run is never made as a user who is not valid.',
				'_user'   => AuthUsers::selector($user),
			]);
		}

		return new self($user, \array_values(\array_unique($rights)), $label);
	}

	/**
	 * The same run, as another user: the run signs in as them, with the same rights at most. Never
	 * as someone with more power than the user it runs as ({@see ActingAs::mayActAs()}).
	 *
	 * @throws ForbiddenException when the user has more power than the one the run is
	 */
	public function signIn(AuthUserInterface $as): self
	{
		$refusal = ActingAs::refusalOf($this->user, $as);

		if (null !== $refusal) {
			throw new ForbiddenException('OZ_AUTH_ACTING_AS_MORE_POWER', ['_reason' => $refusal]);
		}

		return self::of($as, $this->rights, $this->label);
	}

	/**
	 * What keeps the run for later: the user's selector (null for a run as no one), the rights and
	 * the label.
	 *
	 * @return array{user: null|array<string, string>, rights: list<string>, label: string}
	 */
	public function toPayload(): array
	{
		return [
			'user'   => $this->user instanceof RunAuthUser ? null : AuthUsers::selector($this->user),
			'rights' => $this->rights,
			'label'  => $this->label,
		];
	}

	/**
	 * The run a payload kept ({@see self::toPayload()}), checked again: the user must still exist and
	 * be valid.
	 *
	 * @param array{user?: mixed, rights?: mixed, label?: mixed} $payload
	 *
	 * @throws ForbiddenException       when the user is gone or no longer valid
	 * @throws InvalidArgumentException when the payload is not one
	 */
	public static function fromPayload(array $payload): self
	{
		$rights = $payload['rights'] ?? null;
		$label  = $payload['label'] ?? null;
		$user   = $payload['user'] ?? null;

		if (
			!\is_array($rights)
			|| !\array_is_list($rights)
			|| !\is_string($label)
			|| (null !== $user && !\is_array($user))
		) {
			throw new InvalidArgumentException('Not a run\'s payload.');
		}

		/** @var list<string> $rights */
		if (null === $user) {
			return self::of(new RunAuthUser($label, $rights), $rights, $label);
		}

		$found = AuthUsers::identifyBySelector($user);

		if (null === $found) {
			throw new ForbiddenException('OZ_AUTH_NOT_AUTHORIZED', [
				'_reason' => 'The user a run was kept for no longer exists.',
				'_user'   => $user,
			]);
		}

		return self::of($found, $rights, $label);
	}

	/**
	 * What runs: an automation's name, a job's.
	 */
	public function label(): string
	{
		return $this->label;
	}

	/**
	 * The rights the run was declared with.
	 *
	 * @return list<string>
	 */
	public function rights(): array
	{
		return $this->rights;
	}

	/**
	 * Never: a run is not read from a request.
	 *
	 * @throws RuntimeException
	 */
	#[Override]
	public static function get(RouteInfo $ri, string $realm): static
	{
		throw new RuntimeException('A run authentication is never read from a request: it is in no method list.');
	}

	#[Override]
	public function satisfied(): bool
	{
		return false;
	}

	/**
	 * Nothing to check: {@see self::of()} did.
	 */
	#[Override]
	public function authenticate(): void {}

	#[Override]
	public function user(): AuthUserInterface
	{
		return $this->user;
	}

	/**
	 * The declared rights for a run as no one; a person's own rights, capped by them, otherwise.
	 */
	#[Override]
	public function getAccessRights(): AccessRightsInterface
	{
		$declared = new AccessRights(\array_fill_keys($this->rights, 1), false);

		if ($this->user instanceof RunAuthUser) {
			return $declared;
		}

		return AccessRights::of($this->user)->pushScope($declared);
	}

	#[Override]
	public function isScoped(): bool
	{
		return true;
	}

	/**
	 * @throws ForbiddenException
	 */
	#[Override]
	public function ask(): void
	{
		throw new ForbiddenException('OZ_AUTH_NOT_AUTHORIZED');
	}
}
