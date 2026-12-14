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

namespace OZONE\Core\Cli\Db;

use Gobl\DBAL\DbConfig;
use Gobl\DBAL\Drivers\MySQL\MySQL;
use Gobl\DBAL\Drivers\PostgreSQL\PostgreSQL;
use Gobl\DBAL\Drivers\SQLite\SQLite;
use OZONE\Core\Cli\Cmd\DbCmd;
use OZONE\Core\Cli\Process;
use OZONE\Core\Exceptions\RuntimeException;
use PDO;

/**
 * A database copied by its engine's own tools, into one file, and restored from it.
 *
 * The dump is the engine's: it restores into the same engine only. Some tables are dumped without
 * their rows (their structure is kept, so the restored schema is whole): what a copy carries of
 * them, it carries as rows of its own ({@see PortableRows}).
 *
 * The password never reaches a command line, which `ps` shows to every user of the host: MySQL
 * reads it from an option file only the current user can read, PostgreSQL from its environment.
 */
final class NativeDump
{
	/** What is added to a dump's path for the record saying it is complete. */
	public const string MARKER_SUFFIX = '.done';

	/** What is added to a dump's path while it is written. */
	public const string PARTIAL_SUFFIX = '.part';

	/**
	 * Dumps the database into a file, and records that it is whole.
	 *
	 * The dump is written beside the file and moved into its place only once its tool succeeded, it
	 * is not empty, and it ends as its engine ends a complete one (or, for SQLite, the copy passes
	 * SQLite's own check); then a record of it is written next to it ({@see self::MARKER_SUFFIX}):
	 * the engine, the size and the digest. A dump without that record, or that no longer matches it,
	 * is one a process killed half way, and {@see self::restoreChecked()} refuses it.
	 *
	 * @param list<string> $without_rows the full names of the tables whose rows are left out
	 *
	 * @return array{engine: string, file: string, size: int, sha256: string, made_at: int}
	 */
	public static function dumpChecked(string $rdbms, DbConfig $config, string $file, array $without_rows = []): array
	{
		$partial = $file . self::PARTIAL_SUFFIX;

		foreach ([$partial, $file . self::MARKER_SUFFIX] as $stale) {
			if (\file_exists($stale)) {
				\unlink($stale);
			}
		}

		try {
			self::dump($rdbms, $config, $partial, $without_rows);
			self::assertWhole($rdbms, $partial);
		} catch (\Throwable $t) {
			if (\file_exists($partial)) {
				\unlink($partial);
			}

			throw $t;
		}

		if (!\rename($partial, $file)) {
			throw new RuntimeException(\sprintf('%s could not be moved into place.', $file));
		}

		$marker = [
			'engine'  => $rdbms,
			'file'    => \basename($file),
			'size'    => (int) \filesize($file),
			'sha256'  => (string) \hash_file('sha256', $file),
			'made_at' => \time(),
		];

		$json = \json_encode($marker, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);

		if (false === \file_put_contents($file . self::MARKER_SUFFIX, $json)) {
			throw new RuntimeException(\sprintf('The record of %s could not be written.', $file));
		}

		return $marker;
	}

	/**
	 * Restores a dump {@see self::dumpChecked()} recorded as whole, and only such a one.
	 *
	 * @throws RuntimeException naming what is wrong with the dump: missing, not recorded, of another
	 *                          engine, or not the file that was recorded
	 */
	public static function restoreChecked(string $rdbms, DbConfig $config, string $file): void
	{
		$fault = self::fault($file, $rdbms);

		if (null !== $fault) {
			throw new RuntimeException($fault);
		}

		self::restore($rdbms, $config, $file);
	}

	/**
	 * What makes a dump unfit to restore, or null when it is whole: missing, without its record (a
	 * dump cut short), recorded for another engine, or changed since it was recorded.
	 *
	 * @param null|string $rdbms the engine it is to restore into, or null for any
	 */
	public static function fault(string $file, ?string $rdbms = null): ?string
	{
		if (!\is_file($file)) {
			return \sprintf('The backup %s does not exist.', $file);
		}

		$marker = @\file_get_contents($file . self::MARKER_SUFFIX);
		$marker = false === $marker ? null : \json_decode($marker, true);

		if (!\is_array($marker) || !isset($marker['engine'], $marker['size'], $marker['sha256'])) {
			return \sprintf('The backup %s has no record of being complete: it may have been cut short.', $file);
		}

		if (null !== $rdbms && $marker['engine'] !== $rdbms) {
			return \sprintf('The backup %s is of a %s database, and this one is %s.', $file, (string) $marker['engine'], $rdbms);
		}

		if ((int) $marker['size'] !== (int) \filesize($file) || $marker['sha256'] !== \hash_file('sha256', $file)) {
			return \sprintf('The backup %s is not the file that was recorded: it changed since.', $file);
		}

		return null;
	}

	/**
	 * Checks a dump just written ends as a complete one of its engine does.
	 */
	private static function assertWhole(string $rdbms, string $file): void
	{
		$size = \is_file($file) ? (int) \filesize($file) : 0;

		if (0 === $size) {
			throw new RuntimeException(\sprintf('The dump of the %s database is empty.', $rdbms));
		}

		if (SQLite::NAME === $rdbms) {
			$pdo   = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
			$check = $pdo->query('PRAGMA quick_check')?->fetchColumn();
			$pdo   = null;

			if ('ok' !== $check) {
				throw new RuntimeException(\sprintf('The copy of the SQLite database fails its check: %s', (string) $check));
			}

			return;
		}

		// The last lines: what mysqldump and pg_dump write once everything else is written.
		$handle = \fopen($file, 'rb');

		if (false === $handle) {
			throw new RuntimeException(\sprintf('%s could not be read.', $file));
		}

		\fseek($handle, -\min($size, 4096), \SEEK_END);
		$tail = (string) \stream_get_contents($handle);
		\fclose($handle);

		$ends = MySQL::NAME === $rdbms ? '-- Dump completed' : '-- PostgreSQL database dump complete';

		if (!\str_contains($tail, $ends)) {
			throw new RuntimeException(\sprintf(
				'The dump of the %s database does not end as a complete one does ("%s").',
				$rdbms,
				$ends
			));
		}
	}

	/**
	 * The name of the dump file of an engine, as a copy holds it.
	 */
	public static function fileName(string $rdbms): string
	{
		return SQLite::NAME === $rdbms ? 'native.sqlite' : 'native.sql';
	}

	/**
	 * Dumps the database into a file.
	 *
	 * @param list<string> $without_rows the full names of the tables whose rows are left out
	 */
	public static function dump(string $rdbms, DbConfig $config, string $file, array $without_rows): void
	{
		match ($rdbms) {
			MySQL::NAME      => self::dumpMySQL($config, $file, $without_rows),
			PostgreSQL::NAME => self::dumpPostgreSQL($config, $file, $without_rows),
			SQLite::NAME     => self::dumpSQLite($config, $file, $without_rows),
			default          => throw new RuntimeException(\sprintf('A %s database has no native dump.', $rdbms)),
		};
	}

	/**
	 * Restores a dump into the database, replacing every table it holds.
	 */
	public static function restore(string $rdbms, DbConfig $config, string $file): void
	{
		match ($rdbms) {
			MySQL::NAME      => self::restoreMySQL($config, $file),
			PostgreSQL::NAME => self::restorePostgreSQL($config, $file),
			SQLite::NAME     => self::restoreSQLite($config, $file),
			default          => throw new RuntimeException(\sprintf('A %s database has no native restore.', $rdbms)),
		};
	}

	/**
	 * @param list<string> $without_rows
	 */
	private static function dumpMySQL(DbConfig $config, string $file, array $without_rows): void
	{
		$structure = $file . '.structure';

		$dump = static function (array $connect) use ($config, $file, $structure, $without_rows): void {
			$name = $config->getDbName();

			self::mustRun('mysqldump', [
				'mysqldump',
				...$connect,
				// Read in one transaction, so the copy is of one moment; no tablespaces, which ask a
				// privilege (PROCESS) a project's own user does not have.
				'--single-transaction',
				'--no-tablespaces',
				...\array_map(static fn (string $t): string => '--ignore-table=' . $name . '.' . $t, $without_rows),
				'--result-file=' . $file,
				$name,
			]);

			if (!empty($without_rows)) {
				self::mustRun('mysqldump', [
					'mysqldump',
					...$connect,
					'--no-tablespaces',
					'--no-data',
					'--result-file=' . $structure,
					$name,
					...$without_rows,
				]);
			}
		};

		self::withMySQLCredentials($config, $dump);

		if (\is_file($structure)) {
			$append = \file_get_contents($structure);
			\unlink($structure);

			if (false === $append || false === \file_put_contents($file, $append, \FILE_APPEND)) {
				throw new RuntimeException('The structure of the tables dumped without rows could not be written.');
			}
		}
	}

	private static function restoreMySQL(DbConfig $config, string $file): void
	{
		$input = \fopen($file, 'rb');

		if (false === $input) {
			throw new RuntimeException(\sprintf('%s could not be read.', $file));
		}

		try {
			self::withMySQLCredentials($config, static function (array $connect) use ($config, $input): void {
				self::mustRun('mysql', ['mysql', ...$connect, $config->getDbName()], input: $input);
			});
		} finally {
			\fclose($input);
		}
	}

	/**
	 * Runs with the connection options of the MySQL tools, the password in an option file that
	 * exists for the length of the call.
	 *
	 * @param callable(list<string>):void $run
	 */
	private static function withMySQLCredentials(DbConfig $config, callable $run): void
	{
		$pass        = $config->getDbPass();
		$credentials = '' === $pass ? null : DbCmd::mysqlOptionFile($pass);
		$port        = (int) $config->getDbPort();

		try {
			$run([
				// Before every other option, as the tools read it.
				...(null === $credentials ? [] : ['--defaults-extra-file=' . $credentials]),
				'--host=' . $config->getDbHost(),
				...($port > 0 ? ['--port=' . $port] : []),
				'--user=' . $config->getDbUser(),
			]);
		} finally {
			null === $credentials || \unlink($credentials);
		}
	}

	/**
	 * @param list<string> $without_rows
	 */
	private static function dumpPostgreSQL(DbConfig $config, string $file, array $without_rows): void
	{
		self::mustRun('pg_dump', [
			'pg_dump',
			...self::postgreSQLConnect($config),
			// Restored by another user than the one that made it, in a database that may hold the
			// tables already: no owner, no grants, and each object dropped before it is made again.
			'--no-owner',
			'--no-privileges',
			'--clean',
			'--if-exists',
			...\array_map(static fn (string $t): string => '--exclude-table-data=' . $t, $without_rows),
			'--file=' . $file,
		], self::postgreSQLEnv($config));
	}

	private static function restorePostgreSQL(DbConfig $config, string $file): void
	{
		// A pg_dump newer than the server writes a setting the server may not know: pg_dump 17 sets
		// `transaction_timeout`, which stops a restore into an older server at its first lines. It
		// is set to 0, the server's default, so the line is dropped as the dump is read; the file
		// itself is left as it was checked.
		self::mustRun('psql', [
			'sh',
			'-c',
			'sed "/^SET transaction_timeout = 0;\\$/d" "$0" | psql "$@"',
			$file,
			...self::postgreSQLConnect($config),
			'--quiet',
			'--set=ON_ERROR_STOP=1',
		], self::postgreSQLEnv($config));
	}

	/**
	 * @return list<string>
	 */
	private static function postgreSQLConnect(DbConfig $config): array
	{
		$port = (int) $config->getDbPort();

		return [
			'--host=' . $config->getDbHost(),
			...($port > 0 ? ['--port=' . $port] : []),
			'--username=' . $config->getDbUser(),
			'--dbname=' . $config->getDbName(),
			'--no-password',
		];
	}

	/**
	 * @return array<string, string>
	 */
	private static function postgreSQLEnv(DbConfig $config): array
	{
		$pass = $config->getDbPass();

		return '' === $pass ? [] : ['PGPASSWORD' => $pass];
	}

	/**
	 * A copy of one moment, by SQLite itself (`VACUUM INTO`), never a copy of the file, which a
	 * write in progress or a journal beside it would leave inconsistent; then emptied of the rows
	 * left out.
	 *
	 * @param list<string> $without_rows
	 */
	private static function dumpSQLite(DbConfig $config, string $file, array $without_rows): void
	{
		$source = self::sqliteFile($config);

		if (\file_exists($file)) {
			\unlink($file);
		}

		$pdo = new PDO('sqlite:' . $source, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$pdo->exec('VACUUM INTO ' . $pdo->quote($file));
		$pdo = null;

		if (empty($without_rows)) {
			return;
		}

		$copy = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

		foreach ($without_rows as $table) {
			$copy->exec('DELETE FROM "' . \str_replace('"', '""', $table) . '"');
		}

		$copy->exec('VACUUM');
	}

	/**
	 * The dump put in the database file's place in one rename, its journal files taken away first:
	 * left beside the new file, SQLite would replay the old database's journal into it.
	 */
	private static function restoreSQLite(DbConfig $config, string $file): void
	{
		$target = self::sqliteFile($config, false);
		$staged = $target . '.importing';

		if (!\copy($file, $staged)) {
			throw new RuntimeException(\sprintf('%s could not be written.', $staged));
		}

		foreach (['-wal', '-shm', '-journal'] as $suffix) {
			if (\file_exists($target . $suffix)) {
				\unlink($target . $suffix);
			}
		}

		if (!\rename($staged, $target)) {
			\unlink($staged);

			throw new RuntimeException(\sprintf('%s could not be replaced.', $target));
		}
	}

	private static function sqliteFile(DbConfig $config, bool $must_exist = true): string
	{
		$file = $config->getDbHost();

		if (':memory:' === $file || '' === $file || ($must_exist && !\is_file($file))) {
			throw new RuntimeException(\sprintf('"%s" is not a SQLite database file.', $file));
		}

		return $file;
	}

	/**
	 * Runs a tool, which must succeed.
	 *
	 * @param list<string>          $command
	 * @param array<string, string> $env
	 * @param null|resource         $input
	 */
	private static function mustRun(string $tool, array $command, array $env = [], mixed $input = null): void
	{
		$process = new Process($command, null, $env, $input, null);
		$process->run();

		if (!$process->isSuccessful()) {
			// A dump of a large database is what a host short of memory kills, and the tool itself
			// then says nothing at all.
			throw new RuntimeException(\sprintf(
				'%s failed%s: %s',
				$tool,
				null !== ($killed = $process->killedPhrase()) ? ', it was ' . $killed : '',
				\trim(\substr($process->getErrorOutput(), -2000))
			));
		}
	}
}
