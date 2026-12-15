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

use Gobl\DBAL\Filters\Filters;
use Gobl\DBAL\Filters\FiltersTableScope;
use Gobl\DBAL\Interfaces\RDBMSInterface;
use Gobl\DBAL\Operator;
use Gobl\DBAL\Queries\QBSelect;
use Gobl\DBAL\Table;
use OZONE\Core\Exceptions\RuntimeException;

/**
 * The rows a grant opens, as gobl filters the action's query is narrowed by.
 *
 * A row scope is gobl's flat filter array (`['owner_id', 'eq', '$reader.id', 'and', ...]`, a
 * nested array a group), with two additions, both resolved here and nowhere else:
 *
 * - a value may be a word naming the reader ({@see AccessReader::TOKENS}), replaced by its value;
 * - a group may be `{via: <relation>, rows?: <a row scope of the relation's target>}`: the rows
 *   having a related row the inner scope opens (any related row without one), whatever the
 *   relation links through -- columns, a pivot table, a morph -- compiled into a subquery of the
 *   host's key (`<key> IN (SELECT ...)`), so the scope stays one query.
 *
 * Nothing is computed: a scope is data, and the same scope opens the same rows to the same reader.
 */
final class RowScope
{
	/** How deep `via` may nest: far beyond a declared chain, short of a runaway. */
	public const int MAX_DEPTH = 16;

	public const string VIA  = 'via';
	public const string ROWS = 'rows';

	/**
	 * The scope as gobl filters on `$table`, the reader's words replaced and each `via` a subquery.
	 *
	 * @return null|array null when the scope opens no row to this reader: it names a value of the
	 *                    reader an anonymous one does not have
	 *
	 * @param null|RDBMSInterface $db the database the table is of, the project's when null
	 *
	 * @throws RuntimeException when the scope names a relation the table does not have, or nests `via`
	 *                          deeper than {@see self::MAX_DEPTH}
	 */
	public static function compile(
		Table $table,
		array $rows,
		AccessReader $reader,
		?RDBMSInterface $db = null,
		int $depth = 0
	): ?array {
		$db ??= db();

		if ($depth > self::MAX_DEPTH) {
			throw new RuntimeException(\sprintf(
				'A row scope of the table "%s" nests "via" more than %d levels deep.',
				$table->getName(),
				self::MAX_DEPTH
			));
		}

		if (self::isVia($rows)) {
			return self::via($db, $table, $rows, $reader, $depth);
		}

		$out = [];

		foreach ($rows as $key => $item) {
			if (\is_array($item)) {
				$item = self::isVia($item) || \array_is_list($item) && self::holdsConditions($item)
					? self::compile($table, $item, $reader, $db, $depth)
					: self::values($item, $reader);

				if (null === $item) {
					return null;
				}
			} elseif (AccessReader::isToken($item)) {
				$item = $reader->valueOf($item);

				// No id, no type, or no role to be among: no row is the reader's.
				if (null === $item || [] === $item) {
					return null;
				}
			}

			$out[$key] = $item;
		}

		return $out;
	}

	/**
	 * Whether a scope is a `via` group.
	 */
	public static function isVia(array $rows): bool
	{
		return isset($rows[self::VIA]);
	}

	/**
	 * A `via` group: the host's key among the keys of the hosts whose related rows the inner scope
	 * opens.
	 */
	private static function via(RDBMSInterface $db, Table $table, array $group, AccessReader $reader, int $depth): ?array
	{
		$name  = $group[self::VIA];
		$extra = \array_diff(\array_keys($group), [self::VIA, self::ROWS]);

		if (!\is_string($name) || [] !== $extra) {
			throw new RuntimeException(\sprintf(
				'A "via" group of the table "%s" holds "via", the name of a relation, and "rows" only.',
				$table->getName()
			));
		}

		$relation = $table->getRelation($name) ?? throw new RuntimeException(\sprintf(
			'A row scope of the table "%s" goes via "%s", which is no relation of it.',
			$table->getName(),
			$name
		));

		if (!$table->hasSinglePKColumn()) {
			throw new RuntimeException(\sprintf(
				'A row scope of the table "%s" goes via "%s": only a table keyed by one column can.',
				$table->getName(),
				$name
			));
		}

		$target = $relation->getTargetTable();
		$inner  = [];

		if (isset($group[self::ROWS])) {
			if (!\is_array($group[self::ROWS])) {
				throw new RuntimeException(\sprintf(
					'The "rows" of the "via %s" group of the table "%s" is a row scope of "%s".',
					$name,
					$table->getName(),
					$target->getName()
				));
			}

			$inner = self::compile($target, $group[self::ROWS], $reader, $db, $depth + 1);

			if (null === $inner) {
				return null;
			}
		}

		$key = $table->getSinglePKColumnOrFail();
		$sub = new QBSelect($db);

		$sub->from($target);

		if (!$relation->getLink()->apply($sub)) {
			throw new RuntimeException(\sprintf(
				'The relation "%s" of the table "%s" cannot be followed by a row scope.',
				$name,
				$table->getName()
			));
		}

		$sub->select($table, [$key->getFullName()]);

		if ([] !== $inner) {
			$scope = new FiltersTableScope($target, $sub->getMainAlias($target));

			$scope->allowPrivateColumnInFilters()
				->allowSensitiveColumnInFilters();

			$sub->andWhere(Filters::fromArray($inner, $sub, $scope));
		}

		return [$key->getFullName(), Operator::IN->value, $sub];
	}

	/**
	 * The values of a condition's right operand (an `in` list), the reader's words replaced: the
	 * roles word is a list itself, and is spread into it.
	 */
	private static function values(array $values, AccessReader $reader): ?array
	{
		$out = [];

		foreach ($values as $value) {
			if (AccessReader::isToken($value)) {
				$value = $reader->valueOf($value);

				if (null === $value) {
					return null;
				}

				if (\is_array($value)) {
					\array_push($out, ...$value);

					continue;
				}
			}

			$out[] = $value;
		}

		return [] === $out ? null : $out;
	}

	/**
	 * Whether a list is conditions (a group) rather than the values of an `in`: a group starts with
	 * a column's name followed by an operator, or with a group.
	 */
	private static function holdsConditions(array $list): bool
	{
		$first = $list[0] ?? null;

		if (\is_array($first)) {
			return true;
		}

		return \is_string($first) && \is_string($list[1] ?? null) && null !== Operator::tryFrom(\strtolower($list[1]));
	}
}
