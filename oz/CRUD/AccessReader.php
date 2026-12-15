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

namespace OZONE\Core\CRUD;

use OZONE\Core\App\Context;
use OZONE\Core\Roles\RolesUtils;

/**
 * Who reads, as a grant's row scope and forced values name it: `$reader.id`, `$reader.type` and
 * `$reader.roles` ({@see self::TOKENS}).
 *
 * Nothing computed: the user's identifier, its type and the names of its roles. In a scoped
 * authentication (an API key holding its own rights) the user's roles grant nothing, so none are
 * read, as a role check reads none there.
 */
final readonly class AccessReader
{
	public const string ID    = '$reader.id';
	public const string TYPE  = '$reader.type';
	public const string ROLES = '$reader.roles';

	/** The values a grant may name, by the word that names them. */
	public const array TOKENS = [self::ID, self::TYPE, self::ROLES];

	/**
	 * @param list<string> $roles
	 */
	public function __construct(
		public ?string $id = null,
		public ?string $type = null,
		public array $roles = [],
	) {}

	/**
	 * The reader of a request: nobody when no user is authenticated.
	 */
	public static function of(Context $context): self
	{
		if (!$context->hasAuthenticatedUser()) {
			return new self();
		}

		$user  = $context->auth()->user();
		$roles = [];

		if (!$context->auth()->isScoped()) {
			foreach (RolesUtils::roles($user) as $entry) {
				$roles[] = $entry->getRole()->value;
			}
		}

		return new self($user->getAuthIdentifier(), $user->getAuthUserType(), $roles);
	}

	/**
	 * Whether a request is read by somebody.
	 */
	public function isSomebody(): bool
	{
		return null !== $this->id;
	}

	/**
	 * Whether a value is one of the words naming the reader.
	 */
	public static function isToken(mixed $value): bool
	{
		return \is_string($value) && \in_array($value, self::TOKENS, true);
	}

	/**
	 * The value a word names; null for an anonymous reader's id or type.
	 *
	 * @return null|list<string>|string
	 */
	public function valueOf(string $token): array|string|null
	{
		return match ($token) {
			self::ID    => $this->id,
			self::TYPE  => $this->type,
			self::ROLES => $this->roles,
			default     => throw new \InvalidArgumentException(\sprintf(
				'"%s" names nothing of the reader: %s.',
				$token,
				\implode(', ', self::TOKENS)
			)),
		};
	}
}
