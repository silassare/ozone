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

namespace OZONE\Core\Cli\Copy;

use Gobl\DBAL\Drivers\PostgreSQL\PostgreSQL;
use Gobl\DBAL\Interfaces\RDBMSInterface;
use Gobl\DBAL\Queries\QBUtils;
use Gobl\DBAL\Table;
use Gobl\DBAL\Types\TypeBigint;
use Gobl\DBAL\Types\TypeBool;
use Gobl\DBAL\Types\TypeFloat;
use Gobl\DBAL\Types\TypeInt;
use OZONE\Core\Columns\PersonalData;
use OZONE\Core\Exceptions\RuntimeException;
use PDO;
use SensitiveParameter;

/**
 * A table's rows written as JSON lines, one object per row keyed by the columns' names (never their
 * full names, which carry a table prefix the other database may not share), and read back into
 * any engine.
 *
 * A value is written as the engine stored it, typed by the column's base type: a bool as a JSON
 * boolean, an int or a float as a number, anything else (a decimal, a date, an enum's value, a JSON
 * document) as the string the database holds. Gobl stores each type the same way on every engine,
 * so a row read from one is a row for another. Values are never run through a column's own type
 * on the way in: a type may look the database up to validate (a username not taken), which is a
 * question about the database being filled, not about the row.
 */
final class PortableRows
{
	/** How many rows one read takes, and one insert writes. */
	public const int BATCH = 500;

	/** The most values one insert binds. */
	public const int MAX_PARAMS = 30000;

	/** How a row is written as a line: one line, and no character escaped that need not be. */
	private const int JSON_FLAGS = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR;

	/**
	 * The tables in the order their rows can be written: a table after every table it references.
	 *
	 * A reference to itself is no constraint on the order of tables (its rows are written in the
	 * order of their primary key, which is the order they were made in). A cycle between tables
	 * cannot be written in any order, and is said, naming it.
	 *
	 * @param list<Table> $tables
	 *
	 * @return list<Table>
	 */
	public static function order(array $tables): array
	{
		$by_name = [];

		foreach ($tables as $table) {
			$by_name[$table->getName()] = $table;
		}

		$ordered = [];
		$done    = [];
		$visit   = static function (Table $table, array $path) use (&$visit, &$ordered, &$done, $by_name): void {
			$name = $table->getName();

			if (isset($done[$name])) {
				return;
			}

			// What is in progress is registered on entry: a table met again on its own path is a cycle.
			if (isset($path[$name])) {
				throw new RuntimeException(\sprintf(
					'The tables reference each other in a cycle (%s): their rows cannot be written in any order.',
					\implode(' -> ', [...\array_keys($path), $name])
				));
			}

			$path[$name] = true;

			foreach ($table->getForeignKeyConstraints() as $fk) {
				$ref = $fk->getReferenceTable()->getName();

				if ($ref !== $name && isset($by_name[$ref])) {
					$visit($by_name[$ref], $path);
				}
			}

			$done[$name] = true;
			$ordered[]   = $table;
		};

		foreach ($tables as $table) {
			$visit($table, []);
		}

		return $ordered;
	}

	/**
	 * Writes a table's rows to a file, the rows the condition selects only when there is one.
	 *
	 * @param null|array{0: string, 1: array<string, string>} $where an SQL condition on the table's
	 *                                                               full column names, and its named parameters
	 *
	 * @return int the number of rows written
	 */
	public static function export(RDBMSInterface $db, Table $table, string $file, ?array $where = null): int
	{
		$out = \fopen($file, 'wb');

		if (false === $out) {
			throw new RuntimeException(\sprintf('%s could not be written.', $file));
		}

		$gen     = $db->getGenerator();
		$columns = $table->getColumns();
		$kinds   = [];
		$select  = [];

		foreach ($columns as $column) {
			$name         = $column->getName();
			$kinds[$name] = $column->getType()->getBaseType()->getName();
			$select[]     = $gen->quoteIdentifier($column->getFullName()) . ' AS ' . $gen->quoteIdentifier($name);
		}

		$sql = \sprintf(
			'SELECT %s FROM %s%s ORDER BY %s',
			\implode(', ', $select),
			$gen->quoteIdentifier($table->getFullName()),
			null === $where ? '' : ' WHERE ' . $where[0],
			\implode(', ', \array_map(
				static fn (string $c): string => $gen->quoteIdentifier($table->getColumnOrFail($c)->getFullName()),
				self::orderColumns($table)
			))
		);

		$count = 0;

		try {
			for ($offset = 0;; $offset += self::BATCH) {
				$stmt = $db->select(\sprintf('%s LIMIT %d OFFSET %d', $sql, self::BATCH, $offset), $where[1] ?? null);
				$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

				foreach ($rows as $row) {
					$line = [];

					foreach ($kinds as $name => $kind) {
						$line[$name] = self::read($row[$name] ?? null, $kind);
					}

					\fwrite($out, \json_encode($line, self::JSON_FLAGS) . "\n");
					++$count;
				}

				if (\count($rows) < self::BATCH) {
					break;
				}
			}
		} finally {
			\fclose($out);
		}

		return $count;
	}

	/**
	 * Writes the rows of a file into a table.
	 *
	 * `$personal` holds the table's personal columns, by name: their mark, the value a fixed mark
	 * gives, and their maximum length. They are replaced when `$anonymise_key`, the copy's own key,
	 * is given ({@see PersonalData}), and kept when it is null.
	 *
	 * @param array<string, array{0: PersonalData, 1: mixed, 2: int}> $personal
	 *
	 * @return int the number of rows written
	 */
	public static function import(
		RDBMSInterface $db,
		Table $table,
		string $file,
		array $personal = [],
		#[SensitiveParameter]
		?string $anonymise_key = null
	): int {
		$in = \fopen($file, 'rb');

		if (false === $in) {
			throw new RuntimeException(\sprintf('%s could not be read.', $file));
		}

		$pg    = PostgreSQL::NAME === $db->getType();
		$batch = [];
		$count = 0;

		try {
			while (false !== ($line = \fgets($in))) {
				$line = \trim($line);

				if ('' === $line) {
					continue;
				}

				$row = \json_decode($line, true, 512, \JSON_THROW_ON_ERROR);

				if (!\is_array($row)) {
					throw new RuntimeException(\sprintf('%s holds a line that is not a row.', $file));
				}

				if (null !== $anonymise_key) {
					foreach ($personal as $name => [$kind, $fixed, $max]) {
						if (\array_key_exists($name, $row)) {
							$row[$name] = $kind->replace($row[$name], $anonymise_key, $fixed, $max);
						}
					}
				}

				$batch[] = $row;

				if (\count($batch) >= self::BATCH) {
					$count += self::insert($db, $table, $batch, $pg);
					$batch = [];
				}
			}

			if (!empty($batch)) {
				$count += self::insert($db, $table, $batch, $pg);
			}
		} finally {
			\fclose($in);
		}

		if ($pg) {
			self::resetSequences($db, $table);
		}

		return $count;
	}

	/**
	 * Whether a table holds any row, or any the condition selects.
	 *
	 * @param null|array{0: string, 1: array<string, string>} $where
	 */
	public static function hasRows(RDBMSInterface $db, Table $table, ?array $where = null): bool
	{
		$sql = \sprintf(
			'SELECT 1 FROM %s%s LIMIT 1',
			$db->getGenerator()->quoteIdentifier($table->getFullName()),
			null === $where ? '' : ' WHERE ' . $where[0]
		);

		return false !== $db->select($sql, $where[1] ?? null)->fetchColumn();
	}

	/**
	 * Takes every row out of a table.
	 */
	public static function clear(RDBMSInterface $db, Table $table): void
	{
		$db->delete(\sprintf('DELETE FROM %s', $db->getGenerator()->quoteIdentifier($table->getFullName())));
	}

	/**
	 * A value as the database gave it, typed as the column's base type types it.
	 */
	private static function read(mixed $value, string $kind): bool|float|int|string|null
	{
		if (null === $value) {
			return null;
		}

		return match ($kind) {
			TypeBool::NAME                 => \is_string($value)
				? !\in_array(\strtolower($value), ['0', 'f', 'false', ''], true)
				: (bool) $value,
			TypeInt::NAME, TypeBigint::NAME => self::readInt($value),
			TypeFloat::NAME                => (float) $value,
			default                        => \is_bool($value) ? ($value ? '1' : '0') : (string) $value,
		};
	}

	/**
	 * An integer as a number when it fits PHP's, and as its digits when it does not: a big int
	 * beyond 64 bits would lose its last digits as a float.
	 */
	private static function readInt(mixed $value): int|string
	{
		if (\is_int($value)) {
			return $value;
		}

		$text = \is_scalar($value) ? (string) $value : '';

		return \is_numeric($text) && (string) (int) $text === $text ? (int) $text : $text;
	}

	/**
	 * One insert of many rows.
	 *
	 * @param list<array<string, mixed>> $rows
	 */
	private static function insert(RDBMSInterface $db, Table $table, array $rows, bool $pg): int
	{
		$names = \array_keys($rows[0]);

		// Within the bound parameters every engine takes in one statement (SQLite's is the lowest).
		if (\count($rows) > 1 && \count($rows) * \count($names) > self::MAX_PARAMS) {
			$half = \intdiv(\count($rows), 2);

			return self::insert($db, $table, \array_slice($rows, 0, $half), $pg)
				+ self::insert($db, $table, \array_slice($rows, $half), $pg);
		}

		$gen     = $db->getGenerator();
		$columns = [];

		foreach ($names as $name) {
			$column = $table->getColumn((string) $name) ?? throw new RuntimeException(\sprintf(
				'The table "%s" has no column "%s": the copy was made of another version of the schema.',
				$table->getName(),
				$name
			));

			$columns[] = $gen->quoteIdentifier($column->getFullName());
		}

		$params = [];
		$types  = [];
		$values = [];

		foreach ($rows as $r => $row) {
			$marks = [];

			foreach ($names as $c => $name) {
				$key   = \sprintf('v%d_%d', $r, $c);
				$value = $row[$name] ?? null;

				// A bool is bound as one where the column is a boolean, and as 1 or 0 elsewhere.
				if (\is_bool($value) && !$pg) {
					$value = $value ? 1 : 0;
				}

				$params[$key] = $value;
				$types[$key]  = QBUtils::paramType($value);
				$marks[]      = ':' . $key;
			}

			$values[] = '(' . \implode(', ', $marks) . ')';
		}

		// Executed, never through `insert()`: no id is wanted, and asking PostgreSQL for one when the
		// rows carry their own (`lastval()` before any sequence was used in the session) fails, which
		// aborts the transaction the rows are written in even where the failure is caught.
		$db->execute(\sprintf(
			'INSERT INTO %s (%s) VALUES %s',
			$gen->quoteIdentifier($table->getFullName()),
			\implode(', ', $columns),
			\implode(', ', $values)
		), $params, $types)->closeCursor();

		return \count($rows);
	}

	/**
	 * PostgreSQL's sequences moved past the ids written: rows written with their own ids leave a
	 * sequence where it was, and the next row made would take an id already there.
	 */
	private static function resetSequences(RDBMSInterface $db, Table $table): void
	{
		$gen = $db->getGenerator();

		foreach ($table->getColumns() as $column) {
			if (!$column->getType()->isAutoIncremented()) {
				continue;
			}

			$full = $column->getFullName();

			$db->select(\sprintf(
				'SELECT setval(pg_get_serial_sequence(%s, %s), COALESCE(MAX(%s), 1), MAX(%s) IS NOT NULL) FROM %s',
				$db->getConnection()->quote($gen->quoteIdentifier($table->getFullName())),
				$db->getConnection()->quote($full),
				$gen->quoteIdentifier($full),
				$gen->quoteIdentifier($full),
				$gen->quoteIdentifier($table->getFullName())
			));
		}
	}

	/**
	 * The columns rows are read in the order of: the primary key's, or every column's for a table
	 * without one, so a read in batches neither skips nor repeats a row.
	 *
	 * @return list<string>
	 */
	private static function orderColumns(Table $table): array
	{
		$pk = $table->getPrimaryKeyConstraint();

		if (null !== $pk && !empty($pk->getColumns())) {
			return $pk->getColumns();
		}

		return \array_values(\array_map(static fn ($c): string => $c->getFullName(), $table->getColumns()));
	}
}
