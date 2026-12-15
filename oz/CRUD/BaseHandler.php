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
use Gobl\CRUD\CRUDEventProducer;
use Gobl\CRUD\Enums\ActionType;
use Gobl\CRUD\Events\BeforeCreate;
use Gobl\CRUD\Events\BeforeCreateBulk;
use Gobl\CRUD\Events\BeforeCreateFlush;
use Gobl\CRUD\Events\BeforeDelete;
use Gobl\CRUD\Events\BeforeDeleteAll;
use Gobl\CRUD\Events\BeforeRead;
use Gobl\CRUD\Events\BeforeReadAll;
use Gobl\CRUD\Events\BeforeUpdate;
use Gobl\CRUD\Events\BeforeUpdateAll;
use Gobl\CRUD\Events\BeforeUpdateAllFlush;
use Gobl\CRUD\Events\BeforeUpdateFlush;
use Gobl\DBAL\Column;
use Gobl\DBAL\Table;
use Gobl\ORM\ORM;
use Gobl\ORM\ORMEntity;
use Gobl\ORM\ORMOptions;
use Gobl\ORM\ORMTableQuery;
use InvalidArgumentException;
use OZONE\Core\App\Context;
use OZONE\Core\Columns\ServerFilled;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Forms\Form;
use OZONE\Core\Lang\I18n;
use OZONE\Core\Roles\Enums\Role;
use Throwable;

/**
 * Class BaseHandler.
 *
 * What a table's rules mean, for every handler written on it, by hand or generated.
 *
 * An action holds grants combined with OR ({@see self::grant()}); none for the reader, it is refused.
 * The grants that are for the reader decide:
 * - the rows: a grant without a row scope opens every row, otherwise the action's query is narrowed
 *   to the rows any of their scopes opens, for a read, a read of all, an update, a delete (one or
 *   all) and a relation read alike, so a row outside answers "not found";
 * - a write (create, update one or all): the first of them whose denied columns the write does not
 *   hold and whose checked foreign keys name rows the reader may read takes it, with its forced
 *   values; none, it is refused.
 *
 * An access right `{morph type}.{action}`, resolved at its most specific level set, decides first:
 * allowed bypasses all of it, rows included; denied refuses the action whatever the grants say;
 * set at no level, the grants decide.
 *
 * @template TEntity of ORMEntity
 *
 * @extends TableCRUDListener<TEntity>
 */
abstract class BaseHandler extends TableCRUDListener
{
	/** What an action opens to a reader: every row, some rows, or none. */
	public const string REACH_ALL  = 'all';
	public const string REACH_SOME = 'some';
	public const string REACH_NONE = 'none';

	/** The table actions that write values. */
	public const array WRITES = ['create', 'update', 'update_all'];

	/** What {@see self::$matched} holds for an action an explicit right allowed. */
	private const string BYPASS = 'bypass';

	/**
	 * The handlers built, by table name: what a reader may do on a table is asked of them.
	 *
	 * @var array<string, list<self>>
	 */
	private static array $handlers = [];

	/**
	 * The grants of each action, by table action name ({@see TableActions}).
	 *
	 * @var array<string, list<AllowRuleBuilder>>
	 */
	private array $allow_rules                         = [];
	private ?AllowCheckResult $last_allow_check_result = null;

	/**
	 * The grants the last check of each action found for the reader, for its write to be checked
	 * against when it is flushed; {@see self::BYPASS} when an explicit right allowed it.
	 *
	 * @var array<string, list<AllowRuleBuilder>|string>
	 */
	private array $matched = [];

	public function __construct(protected Table $table)
	{
		// Several rows created at once is not what a table opens by default: administrators only,
		// unless the handler says otherwise, before this or after it (or a reader holds
		// `{morph type}.create_bulk`).
		$bulk = TableActions::nameOf(ActionType::CREATE_BULK);

		if (!isset($this->allow_rules[$bulk])) {
			$this->allow($bulk)->ifRole(Role::ADMIN);
		}

		$this->listen();

		self::$handlers[$table->getName()][] = $this;
	}

	/**
	 * The handlers of a table, in the order they were built.
	 *
	 * @return list<self>
	 */
	public static function of(string $table_name): array
	{
		return self::$handlers[$table_name] ?? [];
	}

	/**
	 * The names of the tables a handler was built for.
	 *
	 * @return list<string>
	 */
	public static function tables(): array
	{
		return \array_keys(self::$handlers);
	}

	/**
	 * What a table lets the reader of `$context` do, by every handler built for it (they all have
	 * to allow, as each one's check runs): each table action as {@see self::REACH_ALL},
	 * {@see self::REACH_SOME} (row-scoped) or {@see self::REACH_NONE}, and for each write it allows
	 * the columns it may write and the values forced on it ({@see self::writeAccess()}).
	 *
	 * @return null|array{
	 *     actions: array<string, string>,
	 *     writes: array<string, array{writable: list<string>, forced: array<string, mixed>}>
	 * } null when no handler was built for the table
	 */
	public static function capabilities(string $table_name, Context $context): ?array
	{
		$handlers = self::of($table_name);

		if ([] === $handlers) {
			return null;
		}

		$order   = [self::REACH_NONE => 0, self::REACH_SOME => 1, self::REACH_ALL => 2];
		$actions = [];
		$writes  = [];

		foreach (TableActions::names() as $action) {
			$reach = self::REACH_ALL;

			foreach ($handlers as $handler) {
				$one = $handler->reach($action, $context)['reach'];

				if ($order[$one] < $order[$reach]) {
					$reach = $one;
				}
			}

			$actions[$action] = $reach;
		}

		foreach (self::WRITES as $action) {
			$access = null;

			foreach ($handlers as $handler) {
				$one = $handler->writeAccess($action, $context);

				if (null === $one) {
					$access = null;

					break;
				}

				$access = null === $access ? $one : [
					'writable' => \array_values(\array_intersect($access['writable'], $one['writable'])),
					'forced'   => $access['forced'] + $one['forced'],
				];
			}

			if (null !== $access) {
				$writes[$action] = $access;
			}
		}

		return ['actions' => $actions, 'writes' => $writes];
	}

	/**
	 * What an action opens to the reader of `$context`, by this handler.
	 *
	 * A right resolved for the action decides first (allowed: every row; refused: none); then the
	 * grants that are for the reader: none, nothing; one without a row scope, every row; otherwise
	 * some rows, or none when no scope opens a row to this reader. A create opens every row it
	 * allows. `grant` is the first grant for the reader, the one a write holding none of its denied
	 * columns is taken by, null when a right decided.
	 *
	 * A grant's own condition ({@see AllowRuleBuilder::when()}) is asked with an empty form and no
	 * row: one that reads them answers for that empty write.
	 *
	 * @param string $action a table action's name ({@see TableActions::names()})
	 *
	 * @return array{reach: string, grant: null|AllowRuleBuilder}
	 */
	public function reach(string $action, Context $context): array
	{
		self::assertAction($action);

		if ($context->hasAuthenticatedUser()) {
			$right = auth($context)->getAccessRights()->decide(\sprintf('%s.%s', $this->table->getMorphType(), $action));

			if (null !== $right) {
				return ['reach' => $right ? self::REACH_ALL : self::REACH_NONE, 'grant' => null];
			}
		}

		$event   = $this->probe($action);
		$matched = [];

		foreach ($this->allow_rules[$action] ?? [] as $grant) {
			if ($grant->allowed($context, $event)->isAllowed()) {
				$matched[] = $grant;
			}
		}

		if ([] === $matched) {
			return ['reach' => self::REACH_NONE, 'grant' => null];
		}

		if (null === self::queryOf($event)) {
			return ['reach' => self::REACH_ALL, 'grant' => $matched[0]];
		}

		$reader = AccessReader::of($context);
		$reach  = self::REACH_NONE;

		foreach ($matched as $grant) {
			$rows = $grant->getRows();

			if (null === $rows) {
				return ['reach' => self::REACH_ALL, 'grant' => $matched[0]];
			}

			$compiled = RowScope::compile($this->table, $rows, $reader);

			if ([] === $compiled) {
				return ['reach' => self::REACH_ALL, 'grant' => $matched[0]];
			}

			if (null !== $compiled) {
				$reach = self::REACH_SOME;
			}
		}

		return ['reach' => $reach, 'grant' => $matched[0]];
	}

	/**
	 * What a write lets the reader of `$context` give: the columns a client may give
	 * ({@see Form::tableFieldColumns()}), less on a create those the server fills
	 * ({@see ServerFilled}), less those the deciding grant denies or forces, and the
	 * values it forces (a reader's word replaced by its value); every column and nothing forced
	 * when a right allows the action. Null when the action is not allowed.
	 *
	 * @param string $action `create`, `update` or `update_all`
	 *
	 * @return null|array{writable: list<string>, forced: array<string, mixed>} column names
	 */
	public function writeAccess(string $action, Context $context): ?array
	{
		['reach' => $reach, 'grant' => $grant] = $this->reach($action, $context);

		if (self::REACH_NONE === $reach) {
			return null;
		}

		$columns = \array_map(static fn (Column $c): string => $c->getName(), Form::tableFieldColumns($this->table));

		// What the server fills on create is never the client's to give there.
		if ('create' === $action) {
			$columns = \array_values(\array_diff($columns, ServerFilled::of($this->table)));
		}

		if (null === $grant) {
			return ['writable' => $columns, 'forced' => []];
		}

		$reader = AccessReader::of($context);
		$forced = [];

		foreach ($grant->getSet() as $name => $value) {
			$forced[$this->table->getColumnOrFail($name)->getName()] = AccessReader::isToken($value)
				? $reader->valueOf($value)
				: $value;
		}

		$out = \array_fill_keys(\array_keys($forced), true);

		foreach ($grant->getDeny() as $name) {
			$out[$this->table->getColumnOrFail($name)->getName()] = true;
		}

		return [
			'writable' => \array_values(\array_filter($columns, static fn (string $c): bool => !isset($out[$c]))),
			'forced'   => $forced,
		];
	}

	/**
	 * Gets the last allow check result.
	 */
	public function getLastAllowCheckResult(): ?AllowCheckResult
	{
		return $this->last_allow_check_result;
	}

	/**
	 * The rule of a table action: one grant, in place of every grant the action had.
	 *
	 * @param string $action a table action's name ({@see TableActions::names()})
	 */
	public function allow(string $action): AllowRuleBuilder
	{
		self::assertAction($action);

		$grant = new AllowRuleBuilder();

		$this->allow_rules[$action] = [$grant];

		return $grant;
	}

	/**
	 * One more grant of a table action, combined with the others with OR.
	 *
	 * @param string $action a table action's name ({@see TableActions::names()})
	 */
	public function grant(string $action): AllowRuleBuilder
	{
		self::assertAction($action);

		$grant = new AllowRuleBuilder();

		$this->allow_rules[$action][] = $grant;

		return $grant;
	}

	/**
	 * The grants of a table action, in the order they were declared.
	 *
	 * @return list<AllowRuleBuilder>
	 */
	public function grants(string $action): array
	{
		self::assertAction($action);

		return $this->allow_rules[$action] ?? [];
	}

	protected function adminOnlyRules(): void
	{
		// we make strict default rules
		// only admins/super-admins or user with explicit access rights can access the table
		$this->allow('create')->ifRole(Role::ADMIN);
		$this->allow('read')->ifRole(Role::ADMIN);
		$this->allow('read_all')->ifRole(Role::ADMIN);
		$this->allow('delete')->ifRole(Role::ADMIN);
		$this->allow('delete_all')->ifRole(Role::ADMIN);
		$this->allow('update')->ifRole(Role::ADMIN);
		$this->allow('update_all')->ifRole(Role::ADMIN);
	}

	/**
	 * @param string $action a table action's name ({@see TableActions::names()})
	 */
	protected function can(string $action, CRUDAction $event): bool
	{
		// The request being handled, whoever it is for: never the context the handler was built in.
		$context = $this->context();

		unset($this->matched[$action]);

		if ($context->hasAuthenticatedUser()) {
			$full_action = \sprintf('%s.%s', $this->table->getMorphType(), $action);

			$right = auth($context)->getAccessRights()->decide($full_action);

			// A right allowing the action allows it, every row and every value included.
			if (true === $right) {
				$this->last_allow_check_result = AllowCheckResult::allow(
					I18n::m('HAS_REQUIRED_ACCESS_RIGHT', [
						'_action' => $full_action,
					])
				);
				$this->matched[$action] = self::BYPASS;

				return true;
			}

			// A right denying it refuses it, whatever the grants say: the more specific wins.
			if (false === $right) {
				$this->last_allow_check_result = AllowCheckResult::reject(
					I18n::m('OZ_ERROR_NOT_ALLOWED', ['_action' => $full_action])
				);

				return false;
			}
		}

		$grants = $this->allow_rules[$action] ?? [];

		if ([] === $grants) {
			// Strict: an action is allowed by a grant or an access right, never by default.
			$this->last_allow_check_result = AllowCheckResult::reject(
				I18n::m('NO_RULE_DEFINED_FOR_ACTION', ['_action' => $action])
			);

			return false;
		}

		$matched = [];
		$allowed = null;
		$refusal = null;

		foreach ($grants as $grant) {
			$result = $grant->allowed($context, $event);

			if ($result->isAllowed()) {
				$matched[] = $grant;
				$allowed ??= $result;
			} else {
				$refusal ??= $result;
			}
		}

		if (null === $allowed) {
			$this->last_allow_check_result = $refusal;

			return false;
		}

		$this->last_allow_check_result = $allowed;
		$this->matched[$action]        = $matched;

		$query = self::queryOf($event);

		if (null !== $query) {
			$this->scopeRows($query, $matched, AccessReader::of($context));
		}

		return true;
	}

	/**
	 * Checks a write against the grants that allowed it, and forces their values: the first grant
	 * whose denied columns it does not hold and whose checked foreign keys name readable rows takes
	 * it.
	 *
	 * @param string $action a table action's name ({@see TableActions::names()})
	 *
	 * @throws ForbiddenException when no grant takes the write
	 */
	protected function checkWrite(string $action, BeforeCreateFlush|BeforeUpdateAllFlush|BeforeUpdateFlush $event): void
	{
		$matched = $this->matched[$action] ?? null;

		unset($this->matched[$action]);

		// Nothing found for it (the check was another handler's), or an explicit right: all open.
		if (null === $matched || \is_string($matched)) {
			return;
		}

		$reader  = AccessReader::of($this->context());
		$form    = $event->getForm();
		$refusal = null;

		foreach ($matched as $grant) {
			try {
				$this->assertWritable($grant, $form);
			} catch (ForbiddenException $e) {
				$refusal ??= $e;

				continue;
			}

			foreach ($grant->getSet() as $column => $value) {
				$value = AccessReader::isToken($value) ? $reader->valueOf($value) : $value;

				$event->setField($column, $value);
			}

			return;
		}

		throw $refusal ?? new ForbiddenException();
	}

	protected function listen(): void
	{
		$this->withCrud(function (CRUDEventProducer $crud): void {
			$crud->onBeforeCreate(fn (BeforeCreate $ev) => $this->can(TableActions::nameOf(ActionType::CREATE), $ev));
			$crud->onBeforeCreateBulk(fn (BeforeCreateBulk $ev) => $this->can(TableActions::nameOf(ActionType::CREATE_BULK), $ev));
			$crud->onBeforeUpdate(fn (BeforeUpdate $ev) => $this->can(TableActions::nameOf(ActionType::UPDATE), $ev));
			$crud->onBeforeUpdateAll(fn (BeforeUpdateAll $ev) => $this->can(TableActions::nameOf(ActionType::UPDATE_ALL), $ev));
			$crud->onBeforeRead(fn (BeforeRead $ev) => $this->can(TableActions::nameOf(ActionType::READ), $ev));
			$crud->onBeforeReadAll(fn (BeforeReadAll $ev) => $this->can(TableActions::nameOf(ActionType::READ_ALL), $ev));
			$crud->onBeforeDelete(fn (BeforeDelete $ev) => $this->can(TableActions::nameOf(ActionType::DELETE), $ev));
			$crud->onBeforeDeleteAll(fn (BeforeDeleteAll $ev) => $this->can(TableActions::nameOf(ActionType::DELETE_ALL), $ev));
			$crud->onBeforeCreateFlush(fn (BeforeCreateFlush $ev) => $this->checkWrite(TableActions::nameOf(ActionType::CREATE), $ev));
			$crud->onBeforeUpdateFlush(fn (BeforeUpdateFlush $ev) => $this->checkWrite(TableActions::nameOf(ActionType::UPDATE), $ev));
			$crud->onBeforeUpdateAllFlush(fn (BeforeUpdateAllFlush $ev) => $this->checkWrite(TableActions::nameOf(ActionType::UPDATE_ALL), $ev));
		});
	}

	/**
	 * Call the factory with the CRUD events of the table.
	 *
	 * @param callable(CRUDEventProducer):void $factory
	 */
	protected function withCrud(callable $factory): void
	{
		$factory($this->crud());
	}

	/**
	 * The CRUD events of the table, by its name: no generated class is loaded.
	 *
	 * Listeners attach while the database initializes, which may happen while a generated class of
	 * this very table is loading: going through the entity then found it missing (`class_exists()` is
	 * false for a class still loading), and the table was left without its rules for the process.
	 */
	protected function crud(): CRUDEventProducer
	{
		return TableCRUD::events($this->table->getName());
	}

	/**
	 * Narrows an action's query to the rows the grants open: every row when one of them has no row
	 * scope, the rows any of their scopes opens otherwise, and no row when none opens one to this
	 * reader.
	 *
	 * @param list<AllowRuleBuilder> $grants
	 */
	private function scopeRows(ORMTableQuery $query, array $grants, AccessReader $reader): void
	{
		$groups = [];

		foreach ($grants as $grant) {
			$rows = $grant->getRows();

			if (null === $rows) {
				return;
			}

			$compiled = RowScope::compile($this->table, $rows, $reader);

			if (null !== $compiled && [] !== $compiled) {
				$groups[] = $compiled;
			} elseif ([] === $compiled) {
				return;
			}
		}

		if ([] === $groups) {
			// No row for this reader: a key is never null.
			$key = $this->table->getPrimaryKeyConstraint()?->getColumns()[0] ?? throw new RuntimeException(\sprintf(
				'The table "%s" has row scopes and no primary key to say "no row" with.',
				$this->table->getName()
			));

			$filters = [$key, 'is_null'];
		} else {
			$filters = self::anyOf($groups);
		}

		// A scope is the server's own: it may read a private or a sensitive column, which a
		// request's filters may not.
		$query->allowPrivateColumnInFilters()
			->allowSensitiveColumnInFilters();

		try {
			$query->where($filters);
		} finally {
			$query->allowPrivateColumnInFilters(false)
				->allowSensitiveColumnInFilters(false);
		}
	}

	/**
	 * Groups combined with OR, as gobl's flat filters write it.
	 *
	 * @param non-empty-list<array> $groups
	 */
	private static function anyOf(array $groups): array
	{
		$out = [];

		foreach ($groups as $i => $group) {
			if ($i > 0) {
				$out[] = 'or';
			}

			$out[] = $group;
		}

		return $out;
	}

	/**
	 * The query an action narrows, for the actions that read or change rows already there.
	 */
	private static function queryOf(CRUDAction $event): ?ORMTableQuery
	{
		return $event instanceof BeforeRead
			|| $event instanceof BeforeReadAll
			|| $event instanceof BeforeUpdate
			|| $event instanceof BeforeUpdateAll
			|| $event instanceof BeforeDelete
			|| $event instanceof BeforeDeleteAll
			? $event->getFilters()
			: null;
	}

	/**
	 * Refuses a write holding a column the grant denies, or a checked foreign key naming a row the
	 * reader may not read.
	 *
	 * @param array<string, mixed> $form by column name, full or short, as the write carries it
	 *
	 * @throws ForbiddenException
	 */
	private function assertWritable(AllowRuleBuilder $grant, array $form): void
	{
		foreach ($grant->getDeny() as $name) {
			$column = $this->table->getColumnOrFail($name);

			if (\array_key_exists($column->getFullName(), $form) || \array_key_exists($column->getName(), $form)) {
				throw new ForbiddenException('OZ_ACCESS_COLUMN_WRITE_DENIED', ['column' => $column->getName()]);
			}
		}

		foreach ($grant->getCheck() as $name) {
			$column = $this->table->getColumnOrFail($name);
			$value  = $form[$column->getFullName()] ?? $form[$column->getName()] ?? null;

			if (null === $value) {
				continue;
			}

			if (!$this->namesReadableRow($column->getFullName(), $value)) {
				throw new ForbiddenException('OZ_ACCESS_REFERENCE_NOT_READABLE', ['column' => $column->getName()]);
			}
		}
	}

	/**
	 * Whether the row a foreign key column's value names is one the reader may read, by the
	 * referenced table's own read rules, its row scope included.
	 */
	private function namesReadableRow(string $full_name, mixed $value): bool
	{
		foreach ($this->table->getForeignKeyConstraints() as $fk) {
			$mapping = $fk->getColumnsMapping();

			if (!isset($mapping[$full_name])) {
				continue;
			}

			$options = ORMOptions::makePaginated(1)->setFilters([$mapping[$full_name], 'eq', $value]);

			try {
				return null !== ORM::ctrl($fk->getReferenceTable())->getItem($options);
			} catch (Throwable) {
				return false;
			}
		}

		throw new RuntimeException(\sprintf(
			'The column "%s" of the table "%s" is checked as a foreign key, and is in none.',
			$full_name,
			$this->table->getName()
		));
	}

	/**
	 * An event of an action with an empty form and no row, for a grant's conditions to be asked
	 * outside a request's own action.
	 */
	private function probe(string $action): CRUDAction
	{
		$query = fn (): ORMTableQuery => ORM::query($this->table);

		return match ($action) {
			'create'      => new BeforeCreate($this->table, []),
			'create_bulk' => new BeforeCreateBulk($this->table, []),
			'read'        => new BeforeRead($this->table, $query()),
			'read_all'    => new BeforeReadAll($this->table, $query()),
			'update'      => new BeforeUpdate($this->table, $query(), []),
			'update_all'  => new BeforeUpdateAll($this->table, $query(), []),
			'delete'      => new BeforeDelete($this->table, $query()),
			default       => new BeforeDeleteAll($this->table, $query()),
		};
	}

	/**
	 * @throws InvalidArgumentException when the name is no table action's
	 */
	private static function assertAction(string $action): void
	{
		if (!TableActions::isName($action)) {
			throw new InvalidArgumentException('Invalid action: ' . $action);
		}
	}
}
