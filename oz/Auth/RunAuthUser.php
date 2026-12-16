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
use Override;
use OZONE\Core\Access\AccessRights;
use OZONE\Core\Auth\Interfaces\AuthUserInterface;
use PHPUtils\Traits\ArrayCapableTrait;
use SensitiveParameter;

/**
 * Class RunAuthUser.
 *
 * Who a run is when it runs as no person: an automation, a scheduled job. Its type is
 * {@see self::TYPE}, its id the run's name; it holds no role, and exactly the rights it was declared
 * with. It is stored nowhere: nothing signs in as it, and it has no password.
 */
final class RunAuthUser implements AuthUserInterface
{
	use ArrayCapableTrait;

	public const string TYPE = 'run';

	/**
	 * @param string       $name   the run's name: an automation's, a job's
	 * @param list<string> $rights the actions it may do, nothing else
	 */
	public function __construct(private readonly string $name, private readonly array $rights)
	{
		if ('' === \trim($name)) {
			throw new InvalidArgumentException('A run is named.');
		}
	}

	/**
	 * The actions it may do.
	 *
	 * @return list<string>
	 */
	public function getRights(): array
	{
		return $this->rights;
	}

	#[Override]
	public function getAuthUserType(): string
	{
		return self::TYPE;
	}

	#[Override]
	public function getAuthIdentifier(): string
	{
		return $this->name;
	}

	#[Override]
	public function getAuthIdentifiers(): array
	{
		return [
			self::IDENTIFIER_TYPE_ID => $this->name,
		];
	}

	#[Override]
	public function getAuthPassword(): ?string
	{
		return null;
	}

	#[Override]
	public function setAuthPassword(#[SensitiveParameter] string $password_hash): static
	{
		return $this;
	}

	/**
	 * Holds the declared rights, set again at each read: two runs of one name in one process may be
	 * declared with different ones, and the store is shared by name.
	 */
	#[Override]
	public function getAuthUserDataStore(): AuthUserDataStore
	{
		return AuthUserDataStore::getInstance($this, [])
			->setAuthUserAccessRights(new AccessRights(\array_fill_keys($this->rights, 1), false));
	}

	#[Override]
	public function setAuthUserDataStore(AuthUserDataStore $store): static
	{
		return $this;
	}

	#[Override]
	public function isAuthUserValid(): bool
	{
		return true;
	}

	#[Override]
	public function save(): bool
	{
		return true;
	}

	#[Override]
	public function toArray(): array
	{
		return [
			AuthUsers::FIELD_AUTH_USER_TYPE => self::TYPE,
			AuthUsers::FIELD_AUTH_USER_ID   => $this->name,
		];
	}
}
