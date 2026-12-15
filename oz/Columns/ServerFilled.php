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

namespace OZONE\Core\Columns;

use Gobl\DBAL\Column;
use Gobl\DBAL\Table;

/**
 * A column the server fills on create (a project's own listener, a hook), which a client never
 * sends: left out of every create form, as a column a grant forces is, so a form never requires
 * what a client cannot give.
 *
 * The mark is the column's meta under {@see self::META}, read from the schema alone, as
 * {@see PersonalData} is:
 *
 * ```php
 * $tb->foreign('created_by', 'oz_users', 'id')->setMetaKey(ServerFilled::META, true);
 * ```
 *
 * or in a schema file, `'meta' => ['server_filled' => true]` on the column.
 */
final class ServerFilled
{
	/** The meta key a server-filled column is marked under. */
	public const string META = 'server_filled';

	/**
	 * Whether a column is marked server-filled, on the column or on its type.
	 */
	public static function is(Column $column): bool
	{
		// On the column, or on its type: a column a table builder makes from a type is marked
		// through the type until its table is locked, as PersonalData::of() reads it.
		return true === ($column->getMeta()->get(self::META) ?? $column->getType()->getMeta()->get(self::META));
	}

	/**
	 * The names of a table's server-filled columns.
	 *
	 * @return list<string>
	 */
	public static function of(Table $table): array
	{
		$out = [];

		foreach ($table->getColumns(false) as $column) {
			if (self::is($column)) {
				$out[] = $column->getName();
			}
		}

		return $out;
	}
}
