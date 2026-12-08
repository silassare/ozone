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
use OZONE\Core\Cli\Process;
use OZONE\Core\Cli\Utils\Utils;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\FS\FilesManager;
use OZONE\Core\FS\FS;
use OZONE\Core\Lang\EntityTexts;
use OZONE\Core\Lang\Polyglot;
use OZONE\Core\Migrations\Migrations;
use OZONE\Core\Seeders\Seeders;
use OZONE\Core\Utils\Random;
use PHPUtils\FS\PathUtils;
use Throwable;

/**
 * Class DbCmd.
 */
final class DbCmd extends Command
{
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
