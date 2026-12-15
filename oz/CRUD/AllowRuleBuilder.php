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

use Gobl\CRUD\CRUDAction;
use LogicException;
use OZONE\Core\App\Context;
use OZONE\Core\Lang\I18n;
use OZONE\Core\Roles\Enums\Role;
use OZONE\Core\Roles\Enums\RoleStrategy;
use OZONE\Core\Roles\Interfaces\RoleInterface;
use OZONE\Core\Roles\Roles;
use OZONE\Core\Roles\RolesUtils;

/**
 * Class AllowRuleBuilder.
 *
 * One grant of a table action: who it is for, and what it opens to them. An action holds several
 * grants, combined with OR ({@see BaseHandler::grant()}).
 *
 * Who: every condition set must hold (signed in or not, a user type, roles, rights, a condition of
 * the handler's own); a grant with none throws, unless it is said to be for {@see self::anyone()}.
 *
 * What, once it is for the reader:
 * - {@see self::rows()}: the rows it opens ({@see RowScope}), every row without it;
 * - {@see self::set()}: values forced on a create or an update it allows;
 * - {@see self::deny()}: columns it never lets be written;
 * - {@see self::check()}: foreign key columns whose written value must name a row the reader may
 *   read, by the referenced table's own read rules.
 */
class AllowRuleBuilder
{
	protected bool $anyone = false;

	protected ?bool $signed_in = null;

	/**
	 * @var null|array{roles: list<string>, strategy: RoleStrategy, strict: bool}
	 */
	protected ?array $roles_rule = null;

	/**
	 * @var null|list<string>
	 */
	protected ?array $rights = null;

	protected ?array $rows = null;

	/**
	 * @var array<string, mixed>
	 */
	protected array $set = [];

	/**
	 * @var list<string>
	 */
	protected array $deny = [];

	/**
	 * @var list<string>
	 */
	protected array $check = [];

	/**
	 * @var null|array{roles:RoleInterface[], or_at_least:null|RoleInterface, and_when:null|callable(CRUDAction):bool}
	 */
	protected ?array $has_roles = null;

	/**
	 * @var null|array{types:string[], and_when:null|callable(CRUDAction):bool}
	 */
	protected ?array $only_if_user_is = null;

	/**
	 * @var null|callable(CRUDAction):bool
	 */
	protected $condition;

	/**
	 * @param string[]                       $types
	 * @param null|callable(CRUDAction):bool $and_when
	 */
	public function onlyIfIs(array $types, ?callable $and_when = null): void
	{
		$this->only_if_user_is = [
			'types'    => $types,
			'and_when' => $and_when,
		];
	}

	/**
	 * Allowed to a user holding one of `$roles`, or a role weighing at least `$or_at_least`, and
	 * then only where `$and_when` agrees.
	 *
	 * @param RoleInterface[]                $roles
	 * @param null|callable(CRUDAction):bool $and_when
	 */
	public function ifRoles(array $roles, ?RoleInterface $or_at_least, ?callable $and_when = null): void
	{
		$this->has_roles = [
			'roles'       => $roles,
			'or_at_least' => $or_at_least,
			'and_when'    => $and_when,
		];
	}

	/**
	 * @param null|callable(CRUDAction):bool $and_when
	 */
	public function ifRole(RoleInterface $at_least, ?callable $and_when = null): void
	{
		$this->ifRoles([$at_least], $at_least, $and_when);
	}

	/**
	 * @param callable(CRUDAction):bool $when
	 */
	public function when(callable $when): void
	{
		$this->condition = $when;
	}

	/**
	 * For every reader, signed in or not, unless another condition says otherwise.
	 */
	public function anyone(): static
	{
		$this->anyone = true;

		return $this;
	}

	/**
	 * For a signed-in reader only (`true`), or an anonymous one only (`false`).
	 */
	public function signedIn(bool $signed_in = true): static
	{
		$this->signed_in = $signed_in;

		return $this;
	}

	/**
	 * For a reader of one of these user types.
	 *
	 * @param list<string> $types
	 */
	public function types(array $types): static
	{
		$this->onlyIfIs($types);

		return $this;
	}

	/**
	 * For a reader whose roles satisfy `$roles` by `$strategy` ({@see Roles::satisfies()}). A
	 * super administrator passes whatever the list, unless `$strict`.
	 *
	 * @param list<RoleInterface|string> $roles
	 */
	public function roles(array $roles, RoleStrategy $strategy = RoleStrategy::ANY, bool $strict = false): static
	{
		$this->roles_rule = [
			'roles'    => RolesUtils::ensureRolesString($roles),
			'strategy' => $strategy,
			'strict'   => $strict,
		];

		return $this;
	}

	/**
	 * For a reader holding every one of these access rights.
	 *
	 * @param list<string> $rights
	 */
	public function rights(array $rights): static
	{
		$this->rights = $rights;

		return $this;
	}

	/**
	 * The rows this grant opens: a row scope ({@see RowScope}). Without one, every row.
	 */
	public function rows(array $rows): static
	{
		$this->rows = $rows;

		return $this;
	}

	/**
	 * Values forced on a write this grant allows, by column name: a reader's word
	 * ({@see AccessReader::TOKENS}) is replaced by its value.
	 *
	 * @param array<string, mixed> $values
	 */
	public function set(array $values): static
	{
		$this->set = $values;

		return $this;
	}

	/**
	 * Columns a write this grant allows may not hold.
	 *
	 * @param list<string> $columns
	 */
	public function deny(array $columns): static
	{
		$this->deny = $columns;

		return $this;
	}

	/**
	 * Foreign key columns whose written value must name a row the reader may read.
	 *
	 * @param list<string> $columns
	 */
	public function check(array $columns): static
	{
		$this->check = $columns;

		return $this;
	}

	/**
	 * The row scope, null for every row.
	 */
	public function getRows(): ?array
	{
		return $this->rows;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getSet(): array
	{
		return $this->set;
	}

	/**
	 * @return list<string>
	 */
	public function getDeny(): array
	{
		return $this->deny;
	}

	/**
	 * @return list<string>
	 */
	public function getCheck(): array
	{
		return $this->check;
	}

	/**
	 * Whether this grant is for the reader of `$context`: every condition set holds.
	 */
	public function allowed(Context $context, CRUDAction $action): AllowCheckResult
	{
		$configured = $this->anyone;
		$signed     = $context->hasAuthenticatedUser();

		if (null !== $this->signed_in) {
			$configured = true;

			if ($this->signed_in !== $signed) {
				return AllowCheckResult::reject(I18n::m(
					$this->signed_in ? 'OZ_ERROR_UNAUTHENTICATED' : 'OZ_ERROR_NOT_ALLOWED'
				));
			}
		}

		if (isset($this->has_roles)) {
			$configured  = true;
			$roles       = $this->has_roles['roles'];
			$or_at_least = $this->has_roles['or_at_least'];
			$and_when    = $this->has_roles['and_when'] ?? null;

			if (!$signed) {
				return AllowCheckResult::reject(I18n::m('OZ_ERROR_UNAUTHENTICATED'));
			}

			if (!Roles::hasOneOfRoles(user($context), $roles, $or_at_least)) {
				return AllowCheckResult::reject(I18n::m(
					'OZ_ERROR_USER_IS_MISSING_REQUIRED_ROLE',
					[
						'_allowed_roles'    => RolesUtils::ensureRolesString($roles),
						'_or_at_least_role' => $or_at_least?->value,
					]
				));
			}

			if (null !== $and_when && !\call_user_func($and_when, $action)) {
				return AllowCheckResult::reject(I18n::m('CONDITION_NOT_MET'));
			}
		}

		if (isset($this->roles_rule)) {
			$configured = true;

			if (!$signed) {
				return AllowCheckResult::reject(I18n::m('OZ_ERROR_UNAUTHENTICATED'));
			}

			$rule = $this->roles_rule;

			$satisfied = Roles::satisfies(
				user($context),
				$rule['roles'],
				$rule['strategy'],
				$rule['strict'] ? null : Role::SUPER_ADMIN
			);

			if (!$satisfied) {
				return AllowCheckResult::reject(I18n::m(
					'OZ_ERROR_USER_IS_MISSING_REQUIRED_ROLE',
					[
						'_allowed_roles'    => $rule['roles'],
						'_or_at_least_role' => null,
					]
				));
			}
		}

		if (isset($this->only_if_user_is)) {
			$configured = true;
			$types      = $this->only_if_user_is['types'];
			$and_when   = $this->only_if_user_is['and_when'] ?? null;

			if (!$signed) {
				return AllowCheckResult::reject(I18n::m('OZ_ERROR_UNAUTHENTICATED'));
			}

			$user_type = user($context)->getAuthUserType();

			if (!\in_array($user_type, $types, true)) {
				return AllowCheckResult::reject(I18n::m(
					'OZ_ERROR_USER_TYPE_NOT_ALLOWED',
					[
						'_allowed_types' => \implode(', ', $types),
						'_user_type'     => $user_type,
					]
				));
			}

			if (null !== $and_when && !\call_user_func($and_when, $action)) {
				return AllowCheckResult::reject(I18n::m('CONDITION_NOT_MET'));
			}
		}

		if (isset($this->rights)) {
			$configured = true;

			if (!$signed || !auth($context)->getAccessRights()->can(...$this->rights)) {
				return AllowCheckResult::reject(I18n::m('OZ_ERROR_NOT_ALLOWED'));
			}
		}

		if (isset($this->condition)) {
			$configured = true;

			if (!\call_user_func($this->condition, $action)) {
				return AllowCheckResult::reject(I18n::m('CONDITION_NOT_MET'));
			}
		}

		if (!$configured) {
			throw new LogicException(
				\sprintf('No rule was set for the action: %s', \get_debug_type($action))
			);
		}

		return AllowCheckResult::allow(I18n::m('CONDITION_MET'));
	}
}
