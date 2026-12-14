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

use Gobl\DBAL\Drivers\SQLite\SQLite;
use Gobl\DBAL\Interfaces\RDBMSInterface;
use Gobl\DBAL\Table;
use OZONE\Core\App\Db;
use OZONE\Core\App\Settings;
use OZONE\Core\Cli\Db\NativeDump;
use OZONE\Core\Columns\PersonalData;
use OZONE\Core\Crypt\DoCrypt;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\FS\Drivers\AbstractLocalStorage;
use OZONE\Core\FS\FileStream;
use OZONE\Core\FS\FS;
use OZONE\Core\Migrations\Migrations;
use OZONE\Core\OZone;
use OZONE\Core\Scopes\StateLayout;
use OZONE\Core\Stores\StateRegistry;
use OZONE\Core\Utils\Env;
use OZONE\Core\Utils\Random;
use PharData;
use PHPUtils\Env\EnvParser;
use SensitiveParameter;
use Throwable;

/**
 * A project's state, copied out of it into one archive and back into a project.
 *
 * What a copy carries is chosen part by part ({@see self::PARTS}). The archive holds a manifest
 * (`manifest.json`: the project, its versions, the engine it came from, what it carries) and:
 *
 * - `db/native.sql` or `db/native.sqlite`: the engine's own dump, the tables of
 *   {@see self::PART_TABLES} without their rows;
 * - `rows/<part>/<table>.jsonl`: rows as {@see PortableRows} writes them, every table's for the
 *   portable form, and always the rows of the part tables a copy carries;
 * - `files/local/`: the project's `data/`, its database file and its temporary files left out;
 * - `files/stored/<id>`: the files of `oz_files` a storage keeps elsewhere than `data/` (an S3
 *   bucket), read through the storage itself;
 * - `secrets/env.sealed`: the project's `.env`, sealed under the operator's key.
 */
final class ProjectState
{
	/** What a copy carries, each chosen on its own. */
	public const array PARTS = ['db', 'files', 'secrets', 'jobs', 'sessions', 'caches'];

	/** The parts an import leaves out unless they are asked for. */
	public const array PARTS_ASKED_ONLY = ['secrets', 'jobs', 'sessions'];

	/**
	 * The tables whose rows belong to a part of their own, not to the database's: a native dump holds
	 * their structure only, and their rows travel as rows, part by part.
	 */
	public const array PART_TABLES = [
		'jobs'     => ['oz_job_batches', 'oz_jobs'],
		'sessions' => ['oz_sessions'],
	];

	/** The key-value store table, whose state rows go with the database and cache rows with `caches`. */
	public const string STORES_TABLE = 'oz_db_stores';

	/** The table of the migrations run: each database keeps its own. */
	public const string MIGRATIONS_TABLE = 'oz_migrations';

	/** The archive's format version, raised when what an older import reads changes. */
	public const int FORMAT = 1;

	/** The shortest key a copy's secrets are sealed under. */
	public const int MIN_KEY_LENGTH = 32;

	/**
	 * The `.env` variables a copy's secrets never write over: the target keeps its own database and
	 * its own object storage, never the source's, which a local copy would otherwise write into.
	 */
	public const array ENV_KEPT_PREFIXES = ['OZ_DB_', 'OZ_MINIO_'];

	public const string FORMAT_NATIVE   = 'native';
	public const string FORMAT_PORTABLE = 'portable';
	public const string FORMAT_AUTO     = 'auto';

	/**
	 * Writes a copy of this project's state into an archive.
	 *
	 * No part at all writes the manifest alone, which is what a copy of a server's secrets is added
	 * to ({@see self::addSecrets()}).
	 *
	 * @param list<string> $parts  some of {@see self::PARTS}
	 * @param string       $format {@see self::FORMAT_NATIVE}, {@see self::FORMAT_PORTABLE}, or
	 *                             {@see self::FORMAT_AUTO} for both, so any engine can import it;
	 *                             native by default, which only the same engine imports
	 *
	 * @return array<string, mixed> the manifest
	 */
	public static function export(
		string $archive,
		array $parts,
		string $format = self::FORMAT_NATIVE,
		#[SensitiveParameter]
		?string $key = null
	): array {
		self::assertParts($parts, true);
		self::assertArchiveName($archive);

		if (\in_array('secrets', $parts, true)) {
			self::assertKey($key);
		}

		$stage = self::stage();

		try {
			$manifest = [
				'format'  => self::FORMAT,
				'project' => [
					'name'      => (string) Settings::get('oz.config', 'OZ_PROJECT_NAME'),
					'namespace' => (string) Settings::get('oz.config', 'OZ_PROJECT_NAMESPACE'),
					'prefix'    => (string) Settings::get('oz.config', 'OZ_PROJECT_PREFIX'),
				],
				'ozone'   => (string) Settings::get('oz.config', 'OZ_OZONE_VERSION'),
				'made_at' => \time(),
				'parts'   => $parts,
				'db'      => null,
				'rows'    => [],
				'files'   => ['local' => false, 'stored' => []],
				'secrets' => null,
			];

			$row_parts = \array_values(\array_intersect($parts, ['db', 'jobs', 'sessions', 'caches']));

			if (!empty($row_parts)) {
				self::exportRows($stage, $row_parts, $format, $manifest);
			}

			if (\in_array('files', $parts, true)) {
				self::exportFiles($stage, $manifest);
			}

			if (\in_array('secrets', $parts, true)) {
				$env = (string) \file_get_contents(OZone::env()->getPath());

				self::writeSealed($stage, $env, (string) $key, $manifest);
			}

			self::writeJson($stage . '/manifest.json', $manifest);
			self::pack($stage, $archive);

			return $manifest;
		} finally {
			self::remove($stage);
		}
	}

	/**
	 * Adds this `.env` content, sealed, to an archive made without it: how a copy of a server's state
	 * takes its secrets, read over SSH and sealed here, so the server never sees the key.
	 *
	 * @return array<string, mixed> the manifest
	 */
	public static function addSecrets(
		string $archive,
		#[SensitiveParameter]
		string $env,
		#[SensitiveParameter]
		string $key
	): array {
		self::assertKey($key);

		$stage = self::unpack($archive);

		try {
			$manifest            = self::manifest($stage);
			$manifest['parts'][] = 'secrets';
			$manifest['parts']   = \array_values(\array_unique($manifest['parts']));

			self::writeSealed($stage, $env, $key, $manifest);
			self::writeJson($stage . '/manifest.json', $manifest);
			self::pack($stage, $archive);

			return $manifest;
		} finally {
			self::remove($stage);
		}
	}

	/**
	 * The secrets an archive carries, opened with the key.
	 */
	public static function openSecrets(string $archive, #[SensitiveParameter] string $key): string
	{
		$stage = self::unpack($archive);

		try {
			return self::readSealed($stage, self::manifest($stage), $key);
		} finally {
			self::remove($stage);
		}
	}

	/**
	 * The manifest of an archive.
	 *
	 * @return array<string, mixed>
	 */
	public static function readManifest(string $archive): array
	{
		$stage = self::unpack($archive);

		try {
			return self::manifest($stage);
		} finally {
			self::remove($stage);
		}
	}

	/**
	 * Writes a copy into this project.
	 *
	 * @param list<string> $parts     the parts taken, some of what the archive carries
	 * @param bool         $anonymise whether personal columns are replaced ({@see PersonalData})
	 * @param bool         $replace   whether a database holding rows may be written over
	 * @param bool         $take_connections whether the secrets write the source's
	 *                                       {@see self::ENV_KEPT_PREFIXES} variables too
	 *
	 * @return array<string, mixed> what was done: the form the database was written in, the rows
	 *                              per table, the files
	 */
	public static function import(
		string $archive,
		array $parts,
		bool $anonymise,
		bool $replace,
		#[SensitiveParameter]
		?string $key = null,
		bool $take_connections = false
	): array {
		self::assertParts($parts);

		$stage = self::unpack($archive);

		try {
			$manifest = self::manifest($stage);
			$carried  = (array) $manifest['parts'];
			$missing  = \array_values(\array_diff($parts, $carried));

			if (!empty($missing)) {
				throw new RuntimeException(\sprintf(
					'The copy does not carry %s: it carries %s.',
					\implode(', ', $missing),
					\implode(', ', $carried)
				));
			}

			$done = self::importReport($parts, $anonymise);

			// Opened first, so a wrong key refuses the import before anything is written; written last.
			$env = null;

			if (\in_array('secrets', $parts, true)) {
				self::assertKey($key);
				$env = self::readSealed($stage, $manifest, (string) $key);
			}

			$row_parts = \array_values(\array_intersect($parts, ['db', 'jobs', 'sessions', 'caches']));

			if (!empty($row_parts)) {
				self::importRows($stage, $manifest, $row_parts, $anonymise, $replace, $done);
			}

			if (\in_array('files', $parts, true)) {
				$done['files'] = self::importFiles($stage, $manifest);
			}

			if (null !== $env) {
				self::mergeEnv(OZone::env()->getPath(), $env, $take_connections);
				$done['secrets'] = true;
			}

			return $done;
		} finally {
			self::remove($stage);
		}
	}

	/**
	 * What an import answers, before anything is written: the parts taken, whether the personal
	 * columns were replaced, the form the database was written in, the rows per table, the files
	 * written, and whether the secrets were.
	 *
	 * @param list<string> $parts
	 *
	 * @return array{parts: list<string>, anonymised: bool, db: null|string, rows: array<string, int>,
	 *               files: int, secrets: bool}
	 */
	public static function importReport(array $parts, bool $anonymise): array
	{
		return [
			'parts'      => $parts,
			'anonymised' => $anonymise,
			'db'         => null,
			'rows'       => [],
			'files'      => 0,
			'secrets'    => false,
		];
	}

	/**
	 * Writes `.env` variables over a file's, but never those of {@see self::ENV_KEPT_PREFIXES}
	 * unless `$take_connections`: the target keeps its own database and object storage by default.
	 *
	 * @return list<string> the names written
	 */
	public static function mergeEnv(
		string $path,
		#[SensitiveParameter]
		string $content,
		bool $take_connections = false
	): array {
		$values = self::envValuesToWrite($content, $take_connections);

		if (!empty($values)) {
			OZone::env()->getPath() === $path ? OZone::env()->patch($values) : new Env($path)->patch($values);
		}

		return \array_keys($values);
	}

	/**
	 * The `.env` variables of a copy's secrets a target takes.
	 *
	 * @return array<string, bool|float|int|string>
	 */
	public static function envValuesToWrite(
		#[SensitiveParameter]
		string $content,
		bool $take_connections = false
	): array {
		$values = [];
		$kept   = $take_connections ? [] : self::ENV_KEPT_PREFIXES;

		foreach (EnvParser::fromString($content)->parse()->getEnvs() as $name => $value) {
			foreach ($kept as $prefix) {
				if (\str_starts_with((string) $name, $prefix)) {
					continue 2;
				}
			}

			if (null !== $value) {
				$values[(string) $name] = $value;
			}
		}

		return $values;
	}

	/**
	 * The personal columns of the tables, by table and column name, as the project's code marks
	 * them now: read from the schema the code declares and not the one a migration recorded, so a
	 * column marked after the last migration is still replaced.
	 *
	 * @return array<string, array<string, array{0: PersonalData, 1: mixed, 2: int}>>
	 */
	public static function personalColumns(): array
	{
		$out = [];

		foreach (Db::dev()->getTables() as $table) {
			foreach ($table->getColumns() as $column) {
				$mark = PersonalData::of($column);

				if (null !== $mark) {
					$out[$table->getName()][$column->getName()] = [$mark[0], $mark[1], PersonalData::maxOf($column)];
				}
			}
		}

		return $out;
	}

	/**
	 * @param list<string>         $parts
	 * @param array<string, mixed> $manifest
	 */
	private static function exportRows(string $stage, array $parts, string $format, array &$manifest): void
	{
		if (!\in_array($format, [self::FORMAT_NATIVE, self::FORMAT_PORTABLE, self::FORMAT_AUTO], true)) {
			throw new RuntimeException(\sprintf(
				'"%s" is not a form of the database: native, portable or auto.',
				$format
			));
		}

		$db     = db();
		$rdbms  = $db->getType();
		$tables = self::tables($db);
		$with   = \in_array('db', $parts, true);
		$native = $with && self::FORMAT_PORTABLE !== $format;
		$whole  = $with && self::FORMAT_NATIVE !== $format;

		if ($with) {
			$manifest['db'] = [
				'engine'       => $rdbms,
				'version'      => Migrations::getCurrentDbVersion(),
				'table_prefix' => $db->getConfig()->getDbTablePrefix(),
				'native'       => null,
				'portable'     => $whole,
			];
		}

		if ($native) {
			$file = 'db/' . NativeDump::fileName($rdbms);
			self::mkdir($stage . '/db');
			$part_tables = \array_filter($tables, static fn (Table $t): bool => null !== self::partOf($t->getName()));

			NativeDump::dump($rdbms, $db->getConfig(), $stage . '/' . $file, \array_values(\array_map(
				static fn (Table $t): string => $t->getFullName(),
				$part_tables
			)));
			$manifest['db']['native'] = $file;
		}

		foreach (PortableRows::order($tables) as $table) {
			$name = $table->getName();
			$part = self::partOf($name);

			if (null === $part) {
				if ($whole) {
					self::exportTable($db, $table, $stage, 'db', null, true, $manifest);
				}

				continue;
			}

			if (self::STORES_TABLE === $part) {
				[$state, $params] = self::stateCondition($table);

				if ($with) {
					self::exportTable($db, $table, $stage, 'db', [$state, $params], false, $manifest);
				}

				if (\in_array('caches', $parts, true)) {
					$caches = ['NOT (' . $state . ')', $params];

					self::exportTable($db, $table, $stage, 'caches', $caches, false, $manifest);
				}

				continue;
			}

			if (\in_array($part, $parts, true)) {
				self::exportTable($db, $table, $stage, $part, null, false, $manifest);
			}
		}
	}

	/**
	 * @param null|array{0: string, 1: array<string, string>} $where
	 * @param bool                                            $in_native whether a native dump holds these rows too
	 * @param array<string, mixed>                   $manifest
	 */
	private static function exportTable(
		RDBMSInterface $db,
		Table $table,
		string $stage,
		string $part,
		?array $where,
		bool $in_native,
		array &$manifest
	): void {
		$file = 'rows/' . $part . '/' . $table->getName() . '.jsonl';

		self::mkdir($stage . '/rows/' . $part);

		$manifest['rows'][] = [
			'part'      => $part,
			'table'     => $table->getName(),
			'file'      => $file,
			'in_native' => $in_native,
			'count'     => PortableRows::export($db, $table, $stage . '/' . $file, $where),
		];
	}

	/**
	 * @param array<string, mixed> $manifest
	 * @param list<string>         $parts
	 * @param array<string, mixed> $done
	 */
	private static function importRows(
		string $stage,
		array $manifest,
		array $parts,
		bool $anonymise,
		bool $replace,
		array &$done
	): void {
		$db     = db();
		$source = \is_array($manifest['db'] ?? null) ? $manifest['db'] : null;
		$with   = \in_array('db', $parts, true);

		if ($with) {
			if (null === $source) {
				throw new RuntimeException('The copy carries no database.');
			}

			$version = Migrations::getCurrentDbVersion();

			if ((int) $source['version'] !== $version) {
				throw new RuntimeException(\sprintf(
					'The copy is of a database at migration %d, and this one is at %d: bring this project'
						. ' to the version of the copy (`oz migrations run`, or the code of that version) first.',
					(int) $source['version'],
					$version
				));
			}
		}

		$tables = self::tables($db);
		$filled = [];

		foreach ($tables as $table) {
			$part = self::partOf($table->getName());

			// The stores' cache rows are no one's data: only the state rows make a database filled.
			$filled_here = self::STORES_TABLE === $part
				? \in_array('db', $parts, true) && PortableRows::hasRows($db, $table, self::stateCondition($table))
				: \in_array($part ?? 'db', $parts, true) && PortableRows::hasRows($db, $table);

			if ($filled_here) {
				$filled[] = $table->getName();
			}
		}

		if (!empty($filled) && !$replace) {
			throw new RuntimeException(\sprintf(
				'The database holds rows (%s): pass --replace to write the copy over them.',
				\implode(', ', \array_slice($filled, 0, 5)) . (\count($filled) > 5 ? ', ...' : '')
			));
		}

		$native = $with
			&& null !== $source
			&& !$anonymise
			&& null !== $source['native']
			&& $source['engine'] === $db->getType()
			&& $source['table_prefix'] === $db->getConfig()->getDbTablePrefix();

		if ($with && null !== $source && !$native && !$source['portable']) {
			throw new RuntimeException(\sprintf(
				'The copy holds the %s dump only, which cannot be written%s: export it again with'
					. ' --format=portable or auto.',
				(string) $source['engine'],
				$anonymise
					? ' with personal columns replaced (--anonymise)'
					: \sprintf(' into a %s database', $db->getType())
			));
		}

		if ($native && null !== $source) {
			NativeDump::restore($db->getType(), $db->getConfig(), $stage . '/' . (string) $source['native']);
			$done['db'] = self::FORMAT_NATIVE;
		} elseif ($with) {
			$done['db'] = self::FORMAT_PORTABLE;
		}

		// A connection of its own: a restored SQLite file is a new file, which the connection opened
		// before it would never see.
		$target   = Db::new();
		$personal = $anonymise ? self::personalColumns() : [];
		$anon_key = $anonymise ? \bin2hex(\random_bytes(32)) : null;
		$by_name  = [];

		foreach ($tables as $table) {
			$by_name[$table->getName()] = $table;
		}

		$target->runInTransaction(static function () use (
			$target,
			$tables,
			$by_name,
			$manifest,
			$parts,
			$native,
			$replace,
			$stage,
			$personal,
			$anon_key,
			&$done
		): void {
			$entries = [];

			foreach ((array) $manifest['rows'] as $entry) {
				if (!\in_array($entry['part'], $parts, true) || ($native && $entry['in_native'])) {
					continue;
				}

				if (!isset($by_name[$entry['table']])) {
					throw new RuntimeException(\sprintf(
						'This project has no table "%s", which the copy holds.',
						$entry['table']
					));
				}

				$entries[$entry['table']][] = $entry;
			}

			if ($replace && !$native) {
				foreach (\array_reverse(PortableRows::order($tables)) as $table) {
					$part = self::partOf($table->getName());
					$part = self::STORES_TABLE === $part ? 'db' : ($part ?? 'db');

					if (\in_array($part, $parts, true) || isset($entries[$table->getName()])) {
						PortableRows::clear($target, $table);
					}
				}
			}

			foreach (PortableRows::order($tables) as $table) {
				foreach ($entries[$table->getName()] ?? [] as $entry) {
					$done['rows'][$entry['part'] . '/' . $entry['table']] = PortableRows::import(
						$target,
						$table,
						$stage . '/' . $entry['file'],
						$personal[$table->getName()] ?? [],
						$anon_key
					);
				}
			}
		});
	}

	/**
	 * @param array<string, mixed> $manifest
	 */
	private static function exportFiles(string $stage, array &$manifest): void
	{
		$data = app()->getDataDir()->getRoot();
		$skip = self::sqliteFiles();

		if (\is_dir($data)) {
			self::copyDir($data, $stage . '/files/local', $skip);
			$manifest['files']['local'] = true;
		}

		$db    = db();
		$files = $db->getTable('oz_files');

		if (null === $files) {
			return;
		}

		$gen  = $db->getGenerator();
		$rows = $db->select(\sprintf(
			'SELECT %s AS id, %s AS storage FROM %s',
			$gen->quoteIdentifier($files->getColumnOrFail('id')->getFullName()),
			$gen->quoteIdentifier($files->getColumnOrFail('storage')->getFullName()),
			$gen->quoteIdentifier($files->getFullName())
		))->fetchAll();

		foreach ($rows as $row) {
			$storage = FS::getStorage((string) $row['storage']);

			if ($storage instanceof AbstractLocalStorage) {
				continue;
			}

			$file = FS::getFileByID((string) $row['id']);

			if (null === $file) {
				continue;
			}

			$path = 'files/stored/' . $row['id'];
			self::mkdir($stage . '/files/stored');

			$stream = $storage->getStream($file);
			$out    = \fopen($stage . '/' . $path, 'wb');

			if (false === $out) {
				throw new RuntimeException(\sprintf('%s could not be written.', $path));
			}

			try {
				while (!$stream->eof()) {
					\fwrite($out, $stream->read(1 << 20));
				}
			} finally {
				\fclose($out);
				$stream->close();
			}

			$manifest['files']['stored'][] = [
				'id'      => (string) $row['id'],
				'storage' => (string) $row['storage'],
				'file'    => $path,
			];
		}
	}

	/**
	 * @param array<string, mixed> $manifest
	 */
	private static function importFiles(string $stage, array $manifest): int
	{
		$count = 0;

		if (!empty($manifest['files']['local'])) {
			$count += self::copyDir($stage . '/files/local', app()->getDataDir()->getRoot(), []);
		}

		foreach ((array) ($manifest['files']['stored'] ?? []) as $entry) {
			$file = FS::getFileByID((string) $entry['id']) ?? throw new RuntimeException(\sprintf(
				'The file %s the copy holds is not in this database: import the database with it (--db).',
				$entry['id']
			));

			$stream = FileStream::fromPath($stage . '/' . $entry['file'], 'rb');

			FS::getStorage($file->getStorage())->write($file, $stream);
			++$count;
		}

		return $count;
	}

	/**
	 * @param array<string, mixed> $manifest
	 */
	private static function writeSealed(
		string $stage,
		#[SensitiveParameter]
		string $env,
		#[SensitiveParameter]
		string $key,
		array &$manifest
	): void {
		$sealed = new DoCrypt()->encrypt($env, $key);

		if (false === $sealed) {
			throw new RuntimeException('The secrets could not be sealed.');
		}

		self::mkdir($stage . '/secrets');
		\file_put_contents($stage . '/secrets/env.sealed', $sealed);
		$manifest['secrets'] = 'secrets/env.sealed';
	}

	/**
	 * @param array<string, mixed> $manifest
	 */
	private static function readSealed(string $stage, array $manifest, #[SensitiveParameter] string $key): string
	{
		$file = \is_string($manifest['secrets'] ?? null) ? $stage . '/' . $manifest['secrets'] : null;

		if (null === $file || !\is_file($file)) {
			throw new RuntimeException('The copy carries no secrets.');
		}

		$env = new DoCrypt()->decrypt((string) \file_get_contents($file), $key);

		if (false === $env) {
			throw new RuntimeException(
				'The secrets could not be opened: the key is not the one they were sealed with.'
			);
		}

		return $env;
	}

	/**
	 * The tables a copy reads and writes: every table of the schema, the migrations' table left out.
	 *
	 * @return list<Table>
	 */
	private static function tables(RDBMSInterface $db): array
	{
		return \array_values(\array_filter(
			$db->getTables(),
			static fn (Table $t): bool => self::MIGRATIONS_TABLE !== $t->getName()
		));
	}

	/**
	 * The part a table's rows belong to: one of {@see self::PART_TABLES}, {@see self::STORES_TABLE},
	 * or null for the database's own.
	 */
	private static function partOf(string $table): ?string
	{
		foreach (self::PART_TABLES as $part => $names) {
			if (\in_array($table, $names, true)) {
				return $part;
			}
		}

		return self::STORES_TABLE === $table ? self::STORES_TABLE : null;
	}

	/**
	 * The condition selecting the rows of the declared state stores ({@see StateRegistry}): a store's
	 * namespace is its name, or its name, a colon and an owner.
	 *
	 * @return array{0: string, 1: array<string, string>}
	 */
	private static function stateCondition(Table $stores): array
	{
		$names  = StateRegistry::names();
		$group  = db()->getGenerator()->quoteIdentifier($stores->getColumnOrFail('group')->getFullName());
		$parts  = [];
		$params = [];

		foreach ($names as $i => $name) {
			$parts[]          = \sprintf(
				'(%1$s = :s%2$d OR SUBSTR(%1$s, 1, %3$d) = :p%2$d)',
				$group,
				$i,
				\strlen($name) + 1
			);
			$params['s' . $i] = $name;
			$params['p' . $i] = $name . ':';
		}

		return [empty($parts) ? '1 = 0' : \implode(' OR ', $parts), $params];
	}

	/**
	 * The files of this project's SQLite database, which the database part carries and `data/` not.
	 *
	 * @return list<string>
	 */
	private static function sqliteFiles(): array
	{
		$db = db();

		if (SQLite::NAME !== $db->getType()) {
			return [];
		}

		$file = (string) \realpath($db->getConfig()->getDbHost());

		return '' === $file ? [] : [$file, $file . '-wal', $file . '-shm', $file . '-journal'];
	}

	/**
	 * @param list<string> $parts
	 */
	private static function assertParts(array $parts, bool $none_ok = false): void
	{
		if (empty($parts) && !$none_ok) {
			throw new RuntimeException(
				'Choose what the copy carries: --db, --files, --secrets, --jobs, --sessions, --caches.'
			);
		}

		$unknown = \array_diff($parts, self::PARTS);

		if (!empty($unknown)) {
			throw new RuntimeException(\sprintf('"%s" is not a part of a copy.', \implode('", "', $unknown)));
		}
	}

	private static function assertArchiveName(string $archive): void
	{
		if (!\str_ends_with($archive, '.tar.gz')) {
			throw new RuntimeException(\sprintf('"%s" does not end in .tar.gz, which a copy is.', $archive));
		}

		if (\file_exists($archive)) {
			throw new RuntimeException(\sprintf('%s exists already: give another --out.', $archive));
		}
	}

	private static function assertKey(#[SensitiveParameter] ?string $key): void
	{
		if (null === $key || \strlen($key) < self::MIN_KEY_LENGTH) {
			throw new RuntimeException(\sprintf(
				'The secrets are sealed under a key of %d characters at least, given on the standard input.',
				self::MIN_KEY_LENGTH
			));
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function manifest(string $stage): array
	{
		$file     = $stage . '/manifest.json';
		$manifest = \is_file($file) ? \json_decode((string) \file_get_contents($file), true) : null;

		if (!\is_array($manifest) || !isset($manifest['format'], $manifest['parts'])) {
			throw new RuntimeException('This is not a copy of a project: it has no manifest.');
		}

		if ((int) $manifest['format'] > self::FORMAT) {
			throw new RuntimeException(\sprintf(
				'The copy was made by a newer OZone (format %d; this one reads %d at most).',
				(int) $manifest['format'],
				self::FORMAT
			));
		}

		/** @var array<string, mixed> $manifest */
		return $manifest;
	}

	/**
	 * Packs a stage into an archive, written whole under a name of its own and then renamed: Phar
	 * keeps every archive a process opened, and refuses to make one again under a name it already
	 * knows, which is what adding the secrets to an archive just read would do.
	 */
	private static function pack(string $stage, string $archive): void
	{
		$tar = \dirname($archive) . DS . Random::fileName('.oz-copy') . '.tar';
		$gz  = $tar . '.gz';

		try {
			$phar = new PharData($tar);
			$phar->buildFromDirectory($stage);
			$phar->compress(\Phar::GZ);
			unset($phar);

			if (!\rename($gz, $archive)) {
				throw new RuntimeException(\sprintf('%s could not be renamed %s.', $gz, $archive));
			}
		} catch (Throwable $t) {
			throw new RuntimeException(\sprintf('%s could not be written: %s', $archive, $t->getMessage()), null, $t);
		} finally {
			foreach ([$tar, $gz] as $left) {
				if (\file_exists($left)) {
					\unlink($left);
				}
			}
		}
	}

	private static function unpack(string $archive): string
	{
		if (!\is_file($archive)) {
			throw new RuntimeException(\sprintf('%s is not a file.', $archive));
		}

		$stage = self::stage();

		try {
			new PharData($archive)->extractTo($stage, null, true);
		} catch (Throwable $t) {
			self::remove($stage);

			throw new RuntimeException(\sprintf('%s is not an archive a copy is written in.', $archive), null, $t);
		}

		return $stage;
	}

	/**
	 * A directory of its own for one copy, readable by the current user alone: it holds the rows and
	 * the dump before they are packed.
	 */
	private static function stage(): string
	{
		$dir = \sys_get_temp_dir() . DS . Random::fileName('oz-copy');

		if (!\mkdir($dir, 0o700, true)) {
			throw new RuntimeException(\sprintf('%s could not be made.', $dir));
		}

		return $dir;
	}

	private static function mkdir(string $dir): void
	{
		if (!\is_dir($dir) && !\mkdir($dir, 0o700, true) && !\is_dir($dir)) {
			throw new RuntimeException(\sprintf('%s could not be made.', $dir));
		}
	}

	/**
	 * Copies a directory's files, links as links, leaving out the paths named and the temporary
	 * files of every scope.
	 *
	 * @param list<string> $skip absolute paths
	 *
	 * @return int the number of files copied
	 */
	private static function copyDir(string $from, string $to, array $skip): int
	{
		self::mkdir($to);

		$count = 0;

		foreach (\scandir($from) ?: [] as $name) {
			if ('.' === $name || '..' === $name || StateLayout::TEMP === $name) {
				continue;
			}

			$src = $from . DS . $name;
			$dst = $to . DS . $name;

			if (\in_array($src, $skip, true) || \in_array((string) \realpath($src), $skip, true)) {
				continue;
			}

			if (\is_link($src)) {
				if (\file_exists($dst) || \is_link($dst)) {
					\unlink($dst);
				}

				\symlink((string) \readlink($src), $dst);
			} elseif (\is_dir($src)) {
				$count += self::copyDir($src, $dst, $skip);
			} elseif (\copy($src, $dst)) {
				++$count;
			} else {
				throw new RuntimeException(\sprintf('%s could not be copied.', $src));
			}
		}

		return $count;
	}

	private static function remove(string $path): void
	{
		if (\is_link($path) || \is_file($path)) {
			\unlink($path);

			return;
		}

		if (!\is_dir($path)) {
			return;
		}

		foreach (\scandir($path) ?: [] as $name) {
			if ('.' !== $name && '..' !== $name) {
				self::remove($path . DS . $name);
			}
		}

		\rmdir($path);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private static function writeJson(string $file, array $data): void
	{
		$flags = \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR;

		\file_put_contents($file, \json_encode($data, $flags));
	}
}
