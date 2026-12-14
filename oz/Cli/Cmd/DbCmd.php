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

namespace OZONE\Core\Cli\Cmd;

use Exception;
use Gobl\DBAL\Drivers\MySQL\MySQL;
use Gobl\DBAL\Drivers\PostgreSQL\PostgreSQL;
use Gobl\DBAL\Drivers\SQLite\SQLite;
use Gobl\ORM\Generators\CSGeneratorDart;
use Gobl\ORM\Generators\CSGeneratorORM;
use Gobl\ORM\Generators\CSGeneratorTS;
use Gobl\ORM\ORM;
use Kli\Exceptions\KliException;
use Kli\Exceptions\KliInputException;
use Kli\Kli;
use Kli\KliArgs;
use OLIUP\CG\PHPNamespace;
use Override;
use OZONE\Core\App\Context;
use OZONE\Core\App\Db;
use OZONE\Core\App\Settings;
use OZONE\Core\Cli\Command;
use OZONE\Core\Cli\Db\DatabaseAdmin;
use OZONE\Core\Cli\Process;
use OZONE\Core\Cli\Utils\Utils;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\FS\FilesManager;
use OZONE\Core\FS\FS;
use OZONE\Core\Lang\EntityTexts;
use OZONE\Core\Lang\Polyglot;
use OZONE\Core\Migrations\Migrations;
use OZONE\Core\OZone;
use OZONE\Core\Seeders\Seeders;
use OZONE\Core\Utils\Random;
use PHPUtils\FS\PathUtils;
use SensitiveParameter;
use Throwable;

/**
 * Class DbCmd.
 */
final class DbCmd extends Command
{
	/** The types `oz db create` makes a database of. */
	public const array CREATE_TYPES = [SQLite::NAME, ...DatabaseAdmin::TYPES];

	/** Where `oz db create` and `oz db check-admin` read the server's administrator from: the environment. */
	public const string ADMIN_USER = 'OZ_DB_ADMIN_USER';

	/** The administrator's password, read from the environment as {@see self::ADMIN_USER} is. */
	public const string ADMIN_PASS = 'OZ_DB_ADMIN_PASS';

	/**
	 * Ensures database backup.
	 *
	 * @throws KliException
	 */
	public static function ensureDBBackup(Kli $cli, ?FilesManager $fm = null): void
	{
		$fm ??= FS::fromRoot();

		$cli->info('Generating database backup ...');

		$db_backup_dir = \escapeshellarg($fm->getRoot());
		$cli->executeString("db backup --dir={$db_backup_dir}");
	}

	#[Override]
	protected function describe(): void
	{
		$this->description('Manage your project database.');

		// action: build database
		$build = $this->action('build', 'To build the database, generate required classes.');

		$build->option('build-all', 'a')
			->description('To build all tables in all namespaces.')
			->bool()
			->def(false);
		$build->option('class-only', 'c')
			->description('To build classes only. If false will try to generate migration.')
			->bool()
			->def(false);
		$build->option('namespace', 'n')
			->description('The namespace of the tables to be generated.')
			->string()
			->pattern(PHPNamespace::NAMESPACE_PATTERN)
			->def(null);

		self::withJsonSupport($build);

		$build->handler($this->build(...));

		// action: seed
		$seed = $this->action('seed', 'Write the reference data the seeders of oz.seeders declare.');
		$seed->option('demo', 'd')
			->description('Also write the demo data, which a production deploy never asks for.')
			->bool()
			->def(false);
		self::withJsonSupport($seed);
		$seed->handler($this->seed(...));

		// action: ts bundle
		$ts_bundle = $this->action('ts-bundle', 'To generate entities classes for TypeScript.');
		$ts_bundle->option('dir', 'd', [], 1)
			->description('The destination directory for the bundle classes.')
			->path()
			->dir()
			->writable()
			->def('.');
		$ts_bundle->option('shapes', 's', [], 2)
			->description(
				'Also write each table\'s shape beside its entity: what a row is, what writing one'
					. ' takes, and what identifies one. The files import a type from "@oweb-io/schema",'
					. ' so a project without that package should not ask for them.'
			)
			->bool()
			->def(false);
		$ts_bundle->option('shapes-only', '', [], 3)
			->description(
				'Write the shapes and nothing else, under gobl/db/shapes: no entity, no enum, no bundle.'
					. ' For a build reading the tables\' structure, which then needs "@oweb-io/schema"'
					. ' and not the entities\' runtime.'
			)
			->bool()
			->def(false);
		$ts_bundle->handler($this->tsBundle(...));

		// action: dart bundle
		$dart_bundle = $this->action('dart-bundle', 'To generate entities classes for Dart.');
		$dart_bundle->option('dir', 'd', [], 1)
			->description('The destination directory for the bundle classes.')
			->path()
			->dir()
			->writable()
			->def('.');
		$dart_bundle->handler($this->dartBundle(...));

		// action: generate database query
		$generate = $this->action('generate', 'Generate database file.');
		$generate->option('dir', 'd', [], 1)
			->description('The destination directory for the database file.')
			->path()
			->dir()
			->writable()
			->def('.');
		$generate->option('namespace', 'n', [], 2)
			->description('The namespace of the tables to be generated.')
			->string()
			->pattern(PHPNamespace::NAMESPACE_PATTERN)
			->def(null);
		$generate->handler($this->generate(...));

		// action: create a database
		$create = $this->action(
			'create',
			'Create this project\'s database, and a user of its own on a server, and write them to its .env.'
		);
		$create->option('rdbms', 'r')
			->description('The database type: ' . \implode(', ', self::CREATE_TYPES) . '.')
			->string()
			->pattern('~^(' . \implode('|', self::CREATE_TYPES) . ')$~', '"%s" is not a database type.')
			->def(SQLite::NAME);
		$create->option('host')
			->description('The database server\'s host, as the project reaches it.')
			->string(1, 255)
			->def('localhost');
		$create->option('port', 'p')
			->description('The database server\'s port; the type\'s own by default.')
			->number()
			->def(0);
		$create->option('name', 'n')
			->description('The database\'s name; from the project\'s name by default.')
			->string()
			->def('');
		$create->option('user', 'u')
			->description('The user made for the project; the database\'s name by default.')
			->string()
			->def('');
		self::withJsonSupport($create);
		$create->handler($this->create(...));

		// action: drop a database, the opposite of create
		$drop = $this->action(
			'drop',
			'Drop a database `create` made, and its user on a server; refused for this project\'s own unless --force.'
		);
		$drop->option('rdbms', 'r')
			->description('The database type: ' . \implode(', ', self::CREATE_TYPES) . '.')
			->string()
			->pattern('~^(' . \implode('|', self::CREATE_TYPES) . ')$~', '"%s" is not a database type.')
			->def(SQLite::NAME);
		$drop->option('host')
			->description('The database server\'s host, as the project reaches it.')
			->string(1, 255)
			->def('localhost');
		$drop->option('port', 'p')
			->description('The database server\'s port; the type\'s own by default.')
			->number()
			->def(0);
		$drop->option('name', 'n')
			->description('The database\'s name; from the project\'s name by default.')
			->string()
			->def('');
		$drop->option('user', 'u')
			->description('The user dropped with it; the database\'s name by default, as `create` makes it.')
			->string()
			->def('');
		$drop->option('force', 'f')
			->description('Drop it even when it is the database this project is configured with.')
			->bool()
			->def(false);
		self::withJsonSupport($drop);
		$drop->handler($this->drop(...));

		// action: prove a server's administrator can make a project's database
		$check_admin = $this->action(
			'check-admin',
			'Prove the database server\'s administrator can make a database, a user and the grant between them, leaving nothing behind.'
		);
		$check_admin->option('rdbms', 'r')
			->description('The server\'s type: ' . \implode(', ', DatabaseAdmin::TYPES) . '.')
			->required()
			->string()
			->pattern('~^(' . \implode('|', DatabaseAdmin::TYPES) . ')$~', '"%s" is not a database server type.');
		$check_admin->option('host')
			->description('The database server\'s host, as the projects reach it.')
			->string(1, 255)
			->def('localhost');
		$check_admin->option('port', 'p')
			->description('The database server\'s port; the type\'s own by default.')
			->number()
			->def(0);
		self::withJsonSupport($check_admin);
		$check_admin->handler($this->checkAdmin(...));

		// action: backup database
		$backup = $this->action('backup', 'Backup database.');
		$backup->option('dir', 'd', [], 1)
			->description('The destination directory for the database backup file.')
			->path()
			->dir()
			->writable()
			->def('.');
		$backup->handler($this->backup(...));

		// action: source database
		$source = $this->action('source', 'Run database query from source file.');
		$source->option('file', 'f', [], 1)
			->description('The database source file.')
			->path()
			->file();
		$source->handler($this->source(...));
	}

	/**
	 * Builds database.
	 *
	 * You should backup your database first.
	 *
	 * @throws KliInputException
	 * @throws KliException
	 */
	private function build(KliArgs $args): void
	{
		Utils::assertProjectLoaded();

		$cli        = $this->getCli();
		$all        = (bool) $args->get('build-all');
		$class_only = (bool) $args->get('class-only');
		$namespace  = $args->get('namespace');

		$db            = db();
		$oz_db_ns      = Db::getOZoneDbNamespace();
		$project_db_ns = Db::getProjectDbNamespace();

		$ns_map = [];

		if ($namespace) {
			$ns_map[$namespace] = 1;
			$found              = $db->getTables($namespace);

			if (empty($found)) {
				throw new KliInputException(\sprintf(
					'There is no tables declared in the namespace: "%s".',
					$namespace
				));
			}
		} else {
			$ns_map[$project_db_ns] = 1;

			if ($all) {
				$ns_map[$oz_db_ns] = 1;

				// for plugins
				$tables = $db->getTables();

				foreach ($tables as $table) {
					$ns = $table->getNamespace();

					if (isset($ns_map[$ns]) || $ns === $oz_db_ns || $ns === $project_db_ns) {
						continue;
					}

					$ns_map[$ns] = 1;
				}
			}
		}

		$gen = new CSGeneratorORM($db);
		$gen->ignorePrivateTables(false);
		$gen->ignorePrivateColumns(false);
		// A candidates provider is handed the request's context: its generated context says so.
		$gen->candidatesContextType(Context::class);

		foreach ($ns_map as $ns => $_) {
			// we (re)generate classes only for tables
			// in the given namespace
			$gen->generate($db->getTables($ns), ORM::getOutputDir($ns));

			$cli->success(\sprintf('database classes generated: "%s".', $ns));
		}

		$texts = self::writeMissingTexts(\array_keys($ns_map));

		if ([] !== $texts['written']) {
			$cli->info(\sprintf(
				'%d text(s) of the tables written to the "%s" catalog, to translate: %s',
				\count($texts['written']),
				$texts['lang'],
				self::catalogPath($texts['lang'])
			));
		}

		if (!$class_only) {
			$cli->executeString('migrations create');
		}

		$not_installed = self::tablesNotInstalled();

		$this->warnTablesNotInstalled($not_installed);

		if ($args->get('json')) {
			$cli->writeJson([
				'namespaces'    => \array_map(static fn (string $ns): array => [
					'namespace' => $ns,
					'dir'       => ORM::getOutputDir($ns),
				], \array_keys($ns_map)),
				'migration'     => !$class_only,
				'not_installed' => $not_installed,
				'texts'         => $texts,
			]);
		}
	}

	/**
	 * Runs the seeders: what is missing is written, and a row that is there is left as it is.
	 */
	private function seed(KliArgs $args): void
	{
		Utils::assertDatabaseAccess();

		$report = Seeders::run((bool) $args->get('demo'));
		$cli    = $this->getCli();

		if ($args->get('json')) {
			$cli->writeJson(['seeders' => $report]);
		}

		foreach ($report as $one) {
			$cli->writeLn(\sprintf(
				'%s%s: %d row(s) written',
				$one['seeder'],
				$one['demo'] ? ' (demo)' : '',
				$one['written']
			));
		}

		$cli->success(\sprintf('%d seeder(s) run.', \count($report)));
	}

	/**
	 * Writes the texts of the tables of the given namespaces that the default language's catalog
	 * misses, into the project's own catalog: each key resolves from this build on, and a translator
	 * adds the other languages.
	 *
	 * @param list<string> $namespaces
	 *
	 * @return array{lang: string, written: list<string>}
	 */
	private static function writeMissingTexts(array $namespaces): array
	{
		$db     = db();
		$lang   = Polyglot::getDefaultLanguage();
		$tables = [];

		foreach ($namespaces as $ns) {
			foreach ($db->getTables($ns) as $table) {
				$tables[] = $table;
			}
		}

		$missing = EntityTexts::missing($tables, $lang);

		// The project's source settings, not its stateful ones: a catalog is checked in with the code.
		Settings::setMany('lang/oz.' . $lang, $missing, null, false);

		return ['lang' => $lang, 'written' => \array_keys($missing)];
	}

	/**
	 * Where the project's own catalog of a language is.
	 */
	private static function catalogPath(string $lang): string
	{
		return app()->getSettingsDir()->resolve('lang/oz.' . $lang . '.php');
	}

	/**
	 * The tables the code's schema declares and the installed database does not have.
	 *
	 * On an installed database the schema is loaded from the migration the database is at, not from
	 * the code (`Db::initStepPrepare()`): a table added since gets no class, and no TypeScript or Dart
	 * entity, until a migration creating it has run.
	 *
	 * @return list<string>
	 */
	private static function tablesNotInstalled(): array
	{
		if (Migrations::DB_NOT_INSTALLED_VERSION === Migrations::getInstalledDbVersion()) {
			return [];
		}

		$installed = db();
		$missing   = [];

		foreach (Db::dev()->getTables() as $table) {
			if (!$installed->hasTable($table->getName())) {
				$missing[] = $table->getName();
			}
		}

		return $missing;
	}

	/**
	 * Says which tables were left out of what was just generated, and what to run.
	 *
	 * @param list<string> $tables
	 */
	private function warnTablesNotInstalled(array $tables): void
	{
		if (empty($tables)) {
			return;
		}

		$this->getCli()
			->warn(\sprintf(
				'%d table(s) of the schema are in no migration the database has run, so nothing was generated'
					. ' for them: %s. Run `oz migrations run` (after `oz db build` or `oz migrations create`'
					. ' has created the migration), then generate again.',
				\count($tables),
				\implode(', ', $tables)
			));
	}

	/**
	 * Creates entities TypeScript bundle.
	 *
	 * @throws Exception
	 */
	private function tsBundle(KliArgs $args): void
	{
		Utils::assertProjectLoaded();

		$cli    = $this->getCli();
		$dir    = $args->get('dir');
		$db     = db();
		$tables = $db->getTables();
		$gen    = new CSGeneratorTS($db);

		$only = (bool) $args->get('shapes-only');

		$gen->generateShapes((bool) $args->get('shapes'));
		$gen->generateShapesOnly($only);
		$gen->generate($tables, $dir);
		$cli->success($only ? 'TypeScript shapes generated.' : 'TypeScript entities bundle generated.')
			->info(PathUtils::resolve($dir, $only ? 'gobl/db/shapes' : 'gobl'));

		$this->warnTablesNotInstalled(self::tablesNotInstalled());
	}

	/**
	 * Creates entities Dart bundle.
	 *
	 * @throws Exception
	 */
	private function dartBundle(KliArgs $args): void
	{
		Utils::assertProjectLoaded();

		$cli    = $this->getCli();
		$dir    = $args->get('dir');
		$db     = db();
		$tables = $db->getTables();
		$gen    = new CSGeneratorDart($db);

		$gen->generate($tables, $dir);
		$cli->success('Dart entities bundle generated.')
			->info(PathUtils::resolve($dir, 'gobl'));

		$this->warnTablesNotInstalled(self::tablesNotInstalled());
	}

	/**
	 * Generate database file.
	 */
	private function generate(KliArgs $args): void
	{
		Utils::assertProjectLoaded();

		$dir       = (string) $args->get('dir');
		$namespace = $args->get('namespace');

		if (empty($namespace)) {
			$namespace = null;
		}
		$query = db()
			->getGenerator()
			->buildDatabase($namespace);

		$file_name = \sprintf('%s.sql', Random::fileName('db'));
		$fm        = FS::from($dir);
		$fm->wf($file_name, $query);

		if (\file_exists($fm->resolve($file_name))) {
			$this->getCli()
				->success('database installation file generated.')
				->writeLn($fm->resolve($file_name));
		} else {
			throw new RuntimeException('database installation file generation fails.');
		}
	}

	/**
	 * Runs database file.
	 */
	private function source(KliArgs $args): void
	{
		Utils::assertDatabaseAccess();

		$file  = (string) $args->get('file');
		$query = \file_get_contents($file);
		$cli   = $this->getCli();

		if (empty($query)) {
			$cli->error(\sprintf('the database source file (%s) is empty.', $file));
		}

		$db = db();

		try {
			$db->executeMulti($query);
			$cli->success('database updated.');
		} catch (Throwable $t) {
			throw new RuntimeException('database update fails. Open log file.', [
				'queries_file' => $file,
			], $t);
		}
	}

	/**
	 * Makes this project's database and writes how to reach it into its `.env`.
	 *
	 * SQLite: a file under the project's `data/`. MySQL and PostgreSQL: the database and a user of
	 * the project's own with a generated password, made by the server's administrator, whose user
	 * and password are read from {@see self::ADMIN_USER} and {@see self::ADMIN_PASS} in the
	 * environment and never from the command line, which `ps` shows to every user of the host.
	 *
	 * Refused where the database or the user exists already: what is made is a new project's, and
	 * an existing one is never taken over. A failure part way takes back what this run made, so it
	 * can be run again as it was.
	 */
	private function create(KliArgs $args): void
	{
		Utils::assertProjectLoaded();

		$cli   = $this->getCli();
		$rdbms = (string) $args->get('rdbms');
		$name  = (string) $args->get('name');
		$name  = DatabaseAdmin::name('' === $name ? self::databaseNameOf((string) Settings::get('oz.config', 'OZ_PROJECT_NAME', 'project')) : $name);
		$env   = OZone::env();

		if (SQLite::NAME === $rdbms) {
			$file = app()->getDataDir()->resolve($name . '.sqlite');

			if (\file_exists($file) && \filesize($file) > 0) {
				throw new RuntimeException(\sprintf('%s exists already: give another --name.', $file));
			}

			app()->getDataDir()->wf($name . '.sqlite', '');

			$made = ['rdbms' => $rdbms, 'host' => $file, 'port' => 0, 'name' => $name, 'user' => ''];

			$env->patch(self::envOf($made, ''));
		} else {
			$host  = (string) $args->get('host');
			$port  = (int) $args->get('port');
			$port  = $port > 0 ? $port : DatabaseAdmin::DEFAULT_PORTS[$rdbms];
			$user  = (string) $args->get('user');
			$user  = '' === $user ? \substr($name, 0, DatabaseAdmin::MYSQL_USER_MAX) : $user;
			$admin = self::adminOf($rdbms, $host, $port, 'Creating a %s database');

			if ($admin->databaseExists($name)) {
				throw new RuntimeException(\sprintf('The database "%s" exists already on %s: give another --name.', $name, $host));
			}

			if ($admin->userExists($user)) {
				throw new RuntimeException(\sprintf('The user "%s" exists already on %s: give another --user.', $user, $host));
			}

			// Long, and of characters no .env, URL or shell reads as anything else.
			$pass = \bin2hex(\random_bytes(24));

			try {
				$admin->createOwned($name, $user, $pass);
			} catch (Throwable $t) {
				throw new RuntimeException(\sprintf('The database "%s" could not be created on %s.', $name, $host), null, $t);
			}

			$made = ['rdbms' => $rdbms, 'host' => $host, 'port' => $port, 'name' => $name, 'user' => $user];

			$env->patch(self::envOf($made, $pass));
		}

		if ($args->get('json')) {
			$cli->writeJson($made);
		}

		$cli->success(\sprintf(
			'Created the %s database "%s"%s, written to %s.',
			$rdbms,
			$name,
			'' === $made['user'] ? '' : \sprintf(' and its user "%s" on %s', $made['user'], $made['host']),
			$env->getPath()
		));
	}

	/**
	 * Drops a database `create` made: on a server, the database and its user, by the server's
	 * administrator read from the environment as `create` reads it; for SQLite, its file under the
	 * project's data directory.
	 *
	 * Refused where the database does not exist, as `create` is where it does: each says what is
	 * there, and a caller that only wants it gone reads the message. Refused for the database this
	 * project's own `.env` names unless --force, since that drops the data the project runs on;
	 * forced, its open sessions are ended, this process's own among them.
	 */
	private function drop(KliArgs $args): void
	{
		Utils::assertProjectLoaded();

		$cli   = $this->getCli();
		$rdbms = (string) $args->get('rdbms');
		$name  = (string) $args->get('name');
		$name  = DatabaseAdmin::name('' === $name ? self::databaseNameOf((string) Settings::get('oz.config', 'OZ_PROJECT_NAME', 'project')) : $name);
		$env   = OZone::env();
		$force = (bool) $args->get('force');
		$own   = static fn (string $host, int $port): bool => $rdbms === (string) $env->get('OZ_DB_RDBMS')
			&& $name === (string) $env->get('OZ_DB_NAME')
			&& $host === (string) $env->get('OZ_DB_HOST')
			&& (SQLite::NAME === $rdbms || $port === (int) $env->get('OZ_DB_PORT'));

		if (SQLite::NAME === $rdbms) {
			$file = app()->getDataDir()->resolve($name . '.sqlite');

			if (!$force && $own($file, 0)) {
				throw new RuntimeException(\sprintf('%s is this project\'s own database: pass --force to drop it.', $file));
			}

			if (!\is_file($file)) {
				throw new RuntimeException(\sprintf('%s does not exist: nothing was dropped.', $file));
			}

			foreach ([$file, $file . '-wal', $file . '-shm', $file . '-journal'] as $part) {
				if (\file_exists($part) && !\unlink($part)) {
					throw new RuntimeException(\sprintf('%s could not be removed.', $part));
				}
			}

			$dropped = ['rdbms' => $rdbms, 'host' => $file, 'port' => 0, 'name' => $name, 'user' => ''];
		} else {
			$host = (string) $args->get('host');
			$port = (int) $args->get('port');
			$port = $port > 0 ? $port : DatabaseAdmin::DEFAULT_PORTS[$rdbms];
			$user = (string) $args->get('user');
			$user = '' === $user ? \substr($name, 0, DatabaseAdmin::MYSQL_USER_MAX) : $user;

			$is_own = $own($host, $port);

			if (!$force && $is_own) {
				throw new RuntimeException(\sprintf(
					'The database "%s" on %s is this project\'s own: pass --force to drop it.',
					$name,
					$host
				));
			}

			$admin = self::adminOf($rdbms, $host, $port, 'Dropping a %s database');

			if (!$admin->databaseExists($name)) {
				throw new RuntimeException(\sprintf('The database "%s" does not exist on %s: nothing was dropped.', $name, $host));
			}

			try {
				// This very process runs the project, whose connection to it PostgreSQL would wait on.
				$admin->dropDatabase($name, $is_own);

				if ($admin->userExists($user)) {
					$admin->dropUser($user);
				} else {
					$user = '';
				}
			} catch (Throwable $t) {
				throw new RuntimeException(\sprintf(
					'The database "%s" could not be dropped on %s: %s',
					$name,
					$host,
					$t->getMessage()
				), null, $t);
			}

			$dropped = ['rdbms' => $rdbms, 'host' => $host, 'port' => $port, 'name' => $name, 'user' => $user];
		}

		if ($args->get('json')) {
			$cli->writeJson($dropped);
		}

		$cli->success(\sprintf(
			'Dropped the %s database "%s"%s.',
			$rdbms,
			$name,
			'' === $dropped['user'] ? '' : \sprintf(' and its user "%s" on %s', $dropped['user'], $dropped['host'])
		));
	}

	/**
	 * Proves the server's administrator, read from the environment, can do what `create` and a
	 * deploy do with it.
	 */
	private function checkAdmin(KliArgs $args): void
	{
		$cli   = $this->getCli();
		$rdbms = (string) $args->get('rdbms');
		$host  = (string) $args->get('host');
		$port  = (int) $args->get('port');
		$port  = $port > 0 ? $port : DatabaseAdmin::DEFAULT_PORTS[$rdbms];
		$admin = self::adminOf($rdbms, $host, $port, 'Checking a %s server');

		$admin->proveRights();

		if ($args->get('json')) {
			$cli->writeJson(['rdbms' => $rdbms, 'host' => $host, 'port' => $port, 'user' => (string) \getenv(self::ADMIN_USER)]);
		}

		$cli->success(\sprintf(
			'The administrator of %s on %s:%d made a database, a user and the grant between them, and took them away again.',
			$rdbms,
			$host,
			$port
		));
	}

	/**
	 * The server's administrator, reached with what the environment holds, never with arguments a
	 * process list would show.
	 *
	 * @param string $doing what needs it, a format taking the type, for the error naming what to set
	 */
	private static function adminOf(string $rdbms, string $host, int $port, string $doing): DatabaseAdmin
	{
		$admin_user = \getenv(self::ADMIN_USER);
		$admin_pass = \getenv(self::ADMIN_PASS);

		if (!\is_string($admin_user) || '' === $admin_user) {
			throw new RuntimeException(\sprintf(
				$doing . ' needs the server\'s administrator: set %s and %s in the environment.',
				$rdbms,
				self::ADMIN_USER,
				self::ADMIN_PASS
			));
		}

		return DatabaseAdmin::connect($rdbms, $host, $port, $admin_user, \is_string($admin_pass) ? $admin_pass : '');
	}

	/**
	 * A database's name made of a project's: lower case, every run of other characters one
	 * underscore, never starting with a digit.
	 */
	public static function databaseNameOf(string $project): string
	{
		$name = \trim((string) \preg_replace('~[^a-z0-9]+~', '_', \strtolower($project)), '_');
		$name = '' === $name ? 'project' : $name;
		$name = \ctype_digit($name[0]) ? '_' . $name : $name;

		return \substr($name, 0, 63);
	}

	/**
	 * The `.env` lines a made database is reached by.
	 *
	 * @param array{rdbms: string, host: string, port: int, name: string, user: string} $made
	 *
	 * @return array<string, array{type: string, value: int|string}>
	 */
	private static function envOf(array $made, #[SensitiveParameter] string $pass): array
	{
		return [
			'OZ_DB_RDBMS' => ['type' => 'string', 'value' => $made['rdbms']],
			'OZ_DB_HOST'  => ['type' => 'string', 'value' => $made['host']],
			'OZ_DB_PORT'  => ['type' => 'number', 'value' => $made['port']],
			'OZ_DB_NAME'  => ['type' => 'string', 'value' => $made['name']],
			'OZ_DB_USER'  => ['type' => 'string', 'value' => $made['user']],
			'OZ_DB_PASS'  => ['type' => 'string', 'value' => $pass],
		];
	}

	/**
	 * Backup database.
	 */
	private function backup(KliArgs $args): void
	{
		Utils::assertDatabaseAccess();

		$dir    = (string) $args->get('dir');
		$cli    = $this->getCli();
		$rdbms  = db()->getType();
		$fm     = FS::from($dir);

		match ($rdbms) {
			MySQL::NAME      => $this->backupMySQL($cli, $fm),
			PostgreSQL::NAME => $this->backupPostgreSQL($cli, $fm),
			SQLite::NAME     => $this->backupSQLite($cli, $fm),
			default          => throw new RuntimeException(\sprintf(
				'database backup is not supported for "%s".',
				$rdbms
			)),
		};
	}

	/**
	 * Backup MySQL database using mysqldump.
	 */
	private function backupMySQL(Kli $cli, FilesManager $fm): void
	{
		$outfile = $fm->resolve(\sprintf('%s.sql', Random::fileName('backup')));
		$config  = db()->getConfig();
		$pass    = $config->getDbPass();

		// The password goes in an option file and never on the command line: `ps` shows a command
		// line to every user on the host, and a failure quotes it. Not in the environment either,
		// which every child of the dump inherits. It is also what `-p` could not do: with an empty
		// password that option made mysqldump prompt for one instead of running.
		$credentials = '' === $pass ? null : self::mysqlOptionFile($pass);

		$cmd = [
			'mysqldump',
			// Before every other option, as mysqldump reads it. Extra and not `--defaults-file`, so
			// the host's own option files are still read.
			...(null === $credentials ? [] : ['--defaults-extra-file=' . $credentials]),
			'-h' . $config->getDbHost(),
			'-u' . $config->getDbUser(),
			$config->getDbName(),
			'--result-file=' . $outfile,
		];

		$process = new Process($cmd);

		try {
			$process->run();
		} finally {
			null === $credentials || \unlink($credentials);
		}

		if ($process->isSuccessful()) {
			$cli->success('database backup file created.')
				->writeLn($outfile);
		} else {
			// A dump of a large database is what a host short of memory kills, and the tool itself
			// then says nothing at all.
			throw new RuntimeException(\sprintf(
				'unable to backup database%s.',
				null !== ($killed = $process->killedPhrase()) ? ': mysqldump was ' . $killed : ''
			), [
				'mysqldump_error'     => $process->getErrorOutput(),
				'mysqldump_exit_code' => $process->getExitCode(),
				'mysqldump_signal'    => $process->killedBy(),
			]);
		}
	}

	/**
	 * An option file holding the database password, for a client that would otherwise take it on the
	 * command line.
	 *
	 * Created empty and locked to this user before the password is written into it: the other order
	 * leaves a window where the file holds the secret and the whole host may read it. In this format
	 * a backslash is the escape character, so it is doubled, and the quotes are what let a password
	 * hold a `#`, which would otherwise start a comment.
	 *
	 * The caller deletes it: it exists for the length of one dump.
	 */
	private static function mysqlOptionFile(string $password): string
	{
		$path = \sys_get_temp_dir() . DS . Random::fileName('oz-mysql') . '.cnf';
		// Exclusive: the name is random, and a file that somehow exists is not one to write a
		// password into. Silenced because the answer is read right here.
		$file = @\fopen($path, 'xb');

		if (false === $file) {
			throw new RuntimeException('unable to write the database credentials file.', [
				'_path' => $path,
			]);
		}

		\chmod($path, 0o600);
		\fwrite($file, \sprintf(
			'[client]%spassword="%s"%s',
			\PHP_EOL,
			\str_replace('\\', '\\\\', $password),
			\PHP_EOL
		));
		\fclose($file);

		return $path;
	}

	/**
	 * Backup PostgreSQL database using pg_dump.
	 */
	private function backupPostgreSQL(Kli $cli, FilesManager $fm): void
	{
		$outfile = $fm->resolve(\sprintf('%s.sql', Random::fileName('backup')));
		$config  = db()->getConfig();

		$env = [];

		if (!empty($config->getDbPass())) {
			$env['PGPASSWORD'] = $config->getDbPass();
		}

		$cmd = [
			'pg_dump',
			'-h',
			$config->getDbHost(),
			'-U',
			$config->getDbUser(),
			'-d',
			$config->getDbName(),
			'-f',
			$outfile,
		];

		$process = new Process($cmd, env: $env);
		$process->run();

		if ($process->isSuccessful()) {
			$cli->success('database backup file created.')
				->writeLn($outfile);
		} else {
			throw new RuntimeException(\sprintf(
				'unable to backup database%s.',
				null !== ($killed = $process->killedPhrase()) ? ': pg_dump was ' . $killed : ''
			), [
				'pg_dump_error'     => $process->getErrorOutput(),
				'pg_dump_exit_code' => $process->getExitCode(),
				'pg_dump_signal'    => $process->killedBy(),
			]);
		}
	}

	/**
	 * Backup SQLite database by copying the database file.
	 */
	private function backupSQLite(Kli $cli, FilesManager $fm): void
	{
		$config  = db()->getConfig();
		$db_file = $config->getDbHost();

		if (':memory:' === $db_file || !\file_exists($db_file)) {
			throw new RuntimeException('unable to backup in-memory or missing SQLite database.');
		}

		$outfile = $fm->resolve(\sprintf('%s.db', Random::fileName('backup')));

		if (!\copy($db_file, $outfile)) {
			throw new RuntimeException('unable to backup SQLite database file.', [
				'source' => $db_file,
				'dest'   => $outfile,
			]);
		}

		$cli->success('database backup file created.')
			->writeLn($outfile);
	}
}
