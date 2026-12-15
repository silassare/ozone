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

namespace OZONE\Core\Migrations;

use Gobl\CRUD\Exceptions\CRUDException;
use Gobl\DBAL\Diff\Diff;
use Gobl\DBAL\Interfaces\MigrationInterface;
use Gobl\DBAL\MigrationMode;
use Gobl\DBAL\MigrationSchema;
use Gobl\Exceptions\GoblException;
use Gobl\ORM\Exceptions\ORMException;
use Gobl\ORM\ORMOptions;
use OZONE\Core\App\Db;
use OZONE\Core\App\Settings;
use OZONE\Core\Db\OZMigration;
use OZONE\Core\Db\OZMigrationsQuery;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\FS\FilesManager;
use OZONE\Core\Migrations\Enums\MigrationsState;
use OZONE\Core\Migrations\Events\MigrationAfterRun;
use OZONE\Core\Migrations\Events\MigrationBeforeRun;
use OZONE\Core\Migrations\Events\MigrationCreated;
use OZONE\Core\Stores\CacheRegistry;
use OZONE\Core\Stores\KeyValueStore;
use OZONE\Core\Utils\Random;
use Throwable;

/**
 * Class Migrations.
 */
final class Migrations
{
	public const int DB_NOT_INSTALLED_VERSION = 0;
	public const int FIRST_VERSION            = 1;

	/**
	 * The directory, in the migrations directory, of the per-table snapshots of the schemas the
	 * migrations leave: PHP files that are no migration, so the scan of migration files skips it.
	 */
	public const string SCHEMAS_DIR = 'schemas';

	/**
	 * Migrations constructor.
	 */
	public function __construct() {}

	/**
	 * Gets the database migrations state.
	 */
	public static function getState(): MigrationsState
	{
		$src_version = self::getSourceCodeDbVersion();
		$db_version  = self::getCurrentDbVersion(true);

		if (self::DB_NOT_INSTALLED_VERSION === $db_version) {
			return MigrationsState::NOT_INSTALLED;
		}

		if ($db_version === $src_version) {
			return MigrationsState::INSTALLED;
		}

		if ($db_version < $src_version) {
			return MigrationsState::PENDING;
		}

		return MigrationsState::ROLLBACK;
	}

	/**
	 * Gets the database version supported by the source code.
	 *
	 * That is the version of the latest migration file: the migration files are what the source
	 * code describes, so they are the only trustworthy answer. `OZ_MIGRATION_VERSION` is not --
	 * it records the version the database is *at* ({@see self::getInstalledDbVersion()}), and is
	 * only written once a migration has run, so a created but unrun migration would be invisible
	 * here and {@see self::getState()} could never report {@see MigrationsState::PENDING}.
	 */
	public static function getSourceCodeDbVersion(): int
	{
		return new self()->getLatestMigration()?->getVersion() ?? self::DB_NOT_INSTALLED_VERSION;
	}

	/**
	 * Gets the database version recorded in the settings, without touching the database.
	 *
	 * `OZ_MIGRATION_VERSION` is written by {@see self::updateMigrationsHistory()} whenever a
	 * migration runs, so it is the version the database is at, known offline. {@see Db::init()}
	 * needs it before there is any connection, to load the schema matching the live database
	 * rather than the newest one on disk.
	 */
	public static function getInstalledDbVersion(): int
	{
		return Settings::get('oz.db.migrations', 'OZ_MIGRATION_VERSION', self::DB_NOT_INSTALLED_VERSION);
	}

	/**
	 * Gets the current database version.
	 *
	 * @param bool $silent if true, the error will be silenced
	 */
	public static function getCurrentDbVersion(bool $silent = false): int
	{
		return self::cache()->remember('db_version', static function () use ($silent) {
			try {
				$qb    = new OZMigrationsQuery();
				$found = $qb->find(ORMOptions::makePaginated(1)->setOrderBy([
					OZMigration::COL_ID => 'DESC',
				]))->fetchClass();

				if ($found) {
					return $found->getVersion();
				}
			} catch (Throwable $t) {
				!$silent && oz_trace('Failed to get current database version.', null, $t);
			}

			return self::DB_NOT_INSTALLED_VERSION;
		});
	}

	/**
	 * Installs the database with the given migration.
	 *
	 * Assumes that the database is not installed.
	 *
	 * @param null|string &$query the query executed, useful for debugging when error
	 *
	 * @throws CRUDException
	 * @throws GoblException
	 * @throws ORMException
	 */
	public function install(MigrationInterface $migration, ?string &$query = null): void
	{
		$mode = MigrationMode::FULL;

		new MigrationBeforeRun($migration, $mode)->dispatch();

		$this->runMigrationQuery($migration, $mode, $query);

		$this->updateMigrationsHistory($migration->getVersion(), $mode);

		new MigrationAfterRun($migration, $mode)->dispatch();
	}

	/**
	 * Updates the database to a given migration.
	 *
	 * @throws CRUDException
	 * @throws GoblException
	 * @throws ORMException
	 */
	public function updateTo(MigrationInterface $migration): void
	{
		$mode = MigrationMode::UP;

		new MigrationBeforeRun($migration, $mode)->dispatch();

		$this->runMigrationQuery($migration, $mode);

		$this->updateMigrationsHistory($migration->getVersion(), $mode);

		new MigrationAfterRun($migration, $mode)->dispatch();
	}

	/**
	 * Rolls back a given migration.
	 *
	 * @throws CRUDException
	 * @throws GoblException
	 * @throws ORMException
	 */
	public function rollback(MigrationInterface $migration): void
	{
		$version  = self::DB_NOT_INSTALLED_VERSION;
		$previous = $this->getPreviousMigration($migration->getVersion());

		if ($previous) {
			$version = $previous->getVersion();
		}

		$mode = MigrationMode::DOWN;

		new MigrationBeforeRun($migration, $mode)->dispatch();

		$this->runMigrationQuery($migration, $mode);

		$this->updateMigrationsHistory($version, $mode);

		new MigrationAfterRun($migration, $mode)->dispatch();
	}

	/**
	 * Create a new migration.
	 *
	 * The {@see $force} parameter is useful when the diff algorithm fails to detect changes but some changes are made.
	 * Like for this case where the `min` and `max` values changes doesn't affect the SQL query generated:
	 *
	 * ```
	 * $nameV1 = [
	 *  'type' => 'string',
	 *  'min'  => 10,
	 *  'max'  => 20,
	 * ];
	 *
	 * $nameV2 = [
	 *  'type' => 'string',
	 *  'min'  => 5,
	 *  'max'  => 30,
	 * ];
	 * ```
	 *
	 * The schema the migration leaves is written as per-table snapshots in {@see self::SCHEMAS_DIR},
	 * shared by every migration that leaves a table as it is.
	 *
	 * With `$replace_latest`, the latest migration is a draft written again: the new one takes its
	 * version and its place, diffed from the migration before it, and the snapshots no kept migration
	 * holds any more are deleted. Only a migration this database has not run is a draft: one that ran
	 * is rolled back first. A draft left with nothing to do is removed.
	 *
	 * @param bool        $force          if true, a migration file will be created even if there are no changes
	 * @param null|string $label          the migration label
	 * @param bool        $replace_latest whether the latest migration is written again rather than followed
	 *
	 * @throws RuntimeException when the latest migration to replace is missing or has run
	 */
	public function create(bool $force, ?string $label = null, bool $replace_latest = false): ?string
	{
		$fm       = app()->getMigrationsDir();
		$scanned  = self::scan($fm);
		$replaced = null;

		if ($replace_latest) {
			$replaced = \array_last($scanned) ?? throw new RuntimeException('There is no migration to replace.');

			$ran = self::getCurrentDbVersion(true);

			if ($replaced[0]->getVersion() <= $ran) {
				throw new RuntimeException(\sprintf(
					'The latest migration (version %d) has run on this database: roll it back first'
						. ' (oz migrations rollback --to-version=%d), then replace it.',
					$replaced[0]->getVersion(),
					$this->getPreviousMigration($replaced[0]->getVersion())?->getVersion() ?? self::DB_NOT_INSTALLED_VERSION
				));
			}

			\array_pop($scanned);
		}

		$latest  = \array_last($scanned)[0] ?? null;
		$db_from = Db::new($latest)->lock();
		$db_to   = Db::dev()->lock();
		$version = null !== $replaced
			? $replaced[0]->getVersion()
			: ($latest ? $latest->getVersion() + 1 : self::FIRST_VERSION);
		$diff    = new Diff($db_from, $db_to);
		$outfile = null;

		if ($force || $diff->hasChanges()) {
			$outfile = $fm->resolve(\sprintf('%s.php', Random::fileName('migration')));

			$fm->wf($outfile, (string) $diff->generateMigrationFile(
				$version,
				$label,
				$fm->resolve(self::SCHEMAS_DIR),
				$fm->getRoot()
			));
		}

		if (null !== $replaced) {
			// Written before the draft goes, so a failure leaves the draft where it was.
			$fm->rm($replaced[1]);

			MigrationSchema::prune(
				$fm->resolve(self::SCHEMAS_DIR),
				\array_map(static fn (array $kept) => $kept[0]->getSchema(), self::scan($fm))
			);
		}

		self::clearCache();

		if (null !== $outfile) {
			new MigrationCreated($version)->dispatch();
		}

		return $outfile;
	}

	/**
	 * Clears the migrations cache.
	 */
	public static function clearCache(): bool
	{
		return self::cache()->clear();
	}

	/**
	 * Gets all migrations.
	 */
	public function migrations(): array
	{
		return self::cache()->remember('migrations', static fn () => self::load(app()->getMigrationsDir()));
	}

	/**
	 * The migrations of a directory, in version order: every PHP file in it, but those of its
	 * {@see self::SCHEMAS_DIR}, must return one.
	 *
	 * @return list<MigrationInterface>
	 *
	 * @throws RuntimeException when a file is no migration, or two have the same version
	 */
	public static function load(FilesManager $fm): array
	{
		return \array_column(self::scan($fm), 0);
	}

	/**
	 * The migrations of a directory with the file each is in, in version order.
	 *
	 * @return list<array{0: MigrationInterface, 1: string}>
	 *
	 * @throws RuntimeException when a file is no migration, or two have the same version
	 */
	private static function scan(FilesManager $fm): array
	{
		$filter     = $fm->filter()
			->isFile()
			->isReadable()
			->notIn(self::SCHEMAS_DIR)
			->name('#\.php$#');
		$migrations = [];

		$duplicates = [];

		foreach ($filter->find() as $file) {
			$path      = $file->getPathname();
			$migration = require $path;

			if ($migration instanceof MigrationInterface) {
				$version = $migration->getVersion();

				if (isset($duplicates[$version])) {
					throw new RuntimeException(
						\sprintf(
							'Duplicate migration version "%s" found in "%s" and "%s"',
							$version,
							$duplicates[$version],
							$path
						)
					);
				}

				$duplicates[$migration->getVersion()] = $file;
				$migrations[]                         = [$migration, $path];
			} else {
				throw new RuntimeException(
					\sprintf(
						'Invalid migration file "%s", it must return an instance of "%s" not "%s"',
						$file,
						MigrationInterface::class,
						\get_debug_type($migration),
					)
				);
			}
		}

		\usort(
			$migrations,
			static fn (array $a, array $b) => $a[0]->getVersion() <=> $b[0]->getVersion()
		);

		return $migrations;
	}

	/**
	 * Gets the latest migration.
	 */
	public function getLatestMigration(): ?MigrationInterface
	{
		$latest = \array_last($this->migrations());

		return $latest instanceof MigrationInterface ? $latest : null;
	}

	/**
	 * Checks if there are pending migrations.
	 */
	public function hasPendingMigrations(): bool
	{
		// Same comparison as getState(), but true for a database that is not installed yet too:
		// its migrations are pending, they have simply never run.
		return self::getCurrentDbVersion(true) < self::getSourceCodeDbVersion();
	}

	/**
	 * Gets the pending migrations.
	 *
	 * @param bool $silent if true, the error will be silenced
	 *
	 * @return MigrationInterface[]
	 */
	public function getPendingMigrations(bool $silent = false): array
	{
		$pending         = [];
		$current_version = self::getCurrentDbVersion($silent);
		$migrations      = $this->migrations();

		foreach ($migrations as $migration) {
			if ($migration->getVersion() <= $current_version) {
				continue;
			}

			$pending[] = $migration;
		}

		return $pending;
	}

	/**
	 * Gets a migration by its version.
	 */
	public function getMigration(int $version): ?MigrationInterface
	{
		$migrations = $this->migrations();

		foreach ($migrations as $migration) {
			if ($migration->getVersion() !== $version) {
				continue;
			}

			return $migration;
		}

		return null;
	}

	/**
	 * Gets the previous migration.
	 */
	public function getPreviousMigration(int $version): ?MigrationInterface
	{
		$migrations = $this->migrations();
		$previous   = null;

		foreach ($migrations as $migration) {
			if ($migration->getVersion() === $version) {
				return $previous;
			}

			$previous = $migration;
		}

		return null;
	}

	/**
	 * Gets the migrations between two versions.
	 *
	 * @return MigrationInterface[]
	 */
	public function getMigrationBetween(int $from_version, int $to_version): array
	{
		$migrations = $this->migrations();
		$between    = [];

		foreach ($migrations as $migration) {
			if (!($migration->getVersion() >= $from_version && $migration->getVersion() <= $to_version)) {
				continue;
			}

			$between[] = $migration;
		}

		return $between;
	}

	/**
	 * Gets the next migration.
	 */
	public function getNextMigration(int $version): ?MigrationInterface
	{
		$migrations = $this->migrations();
		$next       = null;

		foreach ($migrations as $migration) {
			if ($next) {
				return $migration;
			}

			if ($migration->getVersion() === $version) {
				$next = $migration;
			}
		}

		return null;
	}

	/**
	 * Runs a migration query.
	 */
	private function runMigrationQuery(
		MigrationInterface $migration,
		MigrationMode $mode,
		?string &$query = null
	): void {
		$db = MigrationMode::FULL === $mode ? Db::new($migration)->lock() : db();

		$query = match ($mode) {
			MigrationMode::UP   => $migration->up(),
			MigrationMode::DOWN => $migration->down(),
			MigrationMode::FULL => $db->getGenerator()->buildDatabase()
		};
		$proceed = $migration->beforeRun($mode, $query);

		if (\is_string($proceed)) {
			$query = $proceed;
		}

		if (false === $proceed) {
			return;
		}

		$query = \trim($query);
		// may be empty if it was force generated will no change was detected
		if ($query) {
			$db->executeMulti($query);
			$migration->afterRun($mode);
		}
	}

	/**
	 * Gets the migrations cache.
	 */
	private static function cache(): KeyValueStore
	{
		return CacheRegistry::runtime(self::class);
	}

	/**
	 * Updates the migrations history with the current database version.
	 *
	 * @param int           $version the database version to set in the history
	 * @param MigrationMode $mode    the migration mode, if null
	 *
	 * @throws CRUDException
	 * @throws GoblException
	 * @throws ORMException
	 */
	private function updateMigrationsHistory(int $version, MigrationMode $mode): void
	{
		// This is probably an uninstallation so we skip setting the version in this case.
		if (self::DB_NOT_INSTALLED_VERSION === $version) {
			return;
		}

		OZMigration::new()
			->setVersion($version)
			->setMode($mode)
			->setUpdatedAT(\time())
			->save();

		self::clearCache();
		Settings::set('oz.db.migrations', 'OZ_MIGRATION_VERSION', $version);
	}
}
