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

namespace OZONE\Tests\Integration\Services;

use Override;
use OZONE\Core\Testing\DbTestConfig;
use OZONE\Core\Testing\OZTestProject;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Integration tests for `oz services generate`.
 *
 * Runs against every configured DB type via a data provider.
 * SQLite is always tested. MySQL / PostgreSQL are tested when their env vars
 * are set (see DbTestConfig::allConfigured()).
 *
 * Each DB type uses its own isolated project directory and independent test
 * chain. Setup order: `oz db build --build-all --class-only` + migrations run
 * MUST precede `oz services generate`.
 *
 * @internal
 */
#[CoversNothing]
final class ServicesGenerateTest extends TestCase
{
	/** The OZone built-in public table we generate a service for. */
	private const string TABLE = 'oz_countries';

	/** Expected generated class name (derived from table name). */
	private const string SERVICE_CLASS = 'OzCountriesService';

	/**
	 * Projects created per RDBMS, kept for tearDownAfterClass.
	 *
	 * @var array<string, OZTestProject>
	 */
	private static array $projects = [];

	/**
	 * SQLite database file per RDBMS key (null for server-based RDBMS).
	 *
	 * @var array<string, null|string>
	 */
	private static array $dbFiles = [];

	#[Override]
	public static function tearDownAfterClass(): void
	{
		foreach (self::$projects as $key => $proj) {
			$proj->destroy();
			$file = self::$dbFiles[$key] ?? null;
			if (null !== $file && \is_file($file)) {
				\unlink($file);
			}
		}
		self::$projects = [];
		self::$dbFiles  = [];
		parent::tearDownAfterClass();
	}

	/**
	 * Creates the test project, sets up DB & ORM classes, runs services generate,
	 * and asserts the command exits cleanly.
	 */
	#[DataProvider('provideDbConfig')]
	public function testGenerateExitsCleanly(DbTestConfig $config): void
	{
		$rdbms  = $config->rdbms;
		$proj   = OZTestProject::create('svcgen-' . $rdbms, shared: true, fresh: true);
		$config = $proj->useDatabase($config);

		self::$projects[$rdbms] = $proj;
		self::$dbFiles[$rdbms]  = $config->isSQLite() ? $config->host : null;

		// ORM classes must exist before migrations can run.
		$proj->oz('db', 'build', '--build-all', '--class-only')->mustRun();
		// Drop all tables so FK constraint names don't collide between test runs.
		$proj->cleanDb();
		// DB must be installed for services generate to access the table schema.
		$proj->oz('migrations', 'create', '--force', '--label=initial')->mustRun();
		$proj->oz('migrations', 'run', '--skip-backup')->mustRun();

		$proc = $proj->oz(
			'services',
			'generate',
			'--table=' . self::TABLE,
			'--class=' . self::SERVICE_CLASS,
			'--base-path=/countries',
		);
		$proc->mustRun();
		self::assertSame(0, $proc->getExitCode(), $proc->getErrorOutput());
	}

	#[DataProvider('provideDbConfig')]
	public function testGeneratedFileExists(DbTestConfig $config): void
	{
		$file = self::getProject($config)->getPath() . '/app/Services/' . self::SERVICE_CLASS . '.php';
		self::assertFileExists($file, 'Generated service file must exist at app/Services/.');
	}

	#[DataProvider('provideDbConfig')]
	public function testGeneratedFileIsValidPhp(DbTestConfig $config): void
	{
		$file = self::getProject($config)->getPath() . '/app/Services/' . self::SERVICE_CLASS . '.php';
		$lint = new Process([\PHP_BINARY, '-l', $file]);
		$lint->run();
		self::assertSame(0, $lint->getExitCode(), 'PHP syntax error in generated service: ' . $lint->getOutput());
	}

	#[DataProvider('provideDbConfig')]
	public function testGeneratedFileContainsClassName(DbTestConfig $config): void
	{
		$file    = self::getProject($config)->getPath() . '/app/Services/' . self::SERVICE_CLASS . '.php';
		$content = \file_get_contents($file);
		self::assertStringContainsString('class ' . self::SERVICE_CLASS, (string) $content);
	}

	/**
	 * The name comes from the base path when none is given, never from the table.
	 */
	#[DataProvider('provideDbConfig')]
	public function testGeneratedServiceIsNamedAfterItsPath(DbTestConfig $config): void
	{
		$file    = self::getProject($config)->getPath() . '/app/Services/' . self::SERVICE_CLASS . '.php';
		$content = (string) \file_get_contents($file);

		self::assertStringContainsString("public const string SERVICE_NAME = 'countries';", $content);
		self::assertStringContainsString("public const string SERVICE_PATH = '/countries';", $content);
	}

	/**
	 * The generated service's routes are exported by name, as a client calls them.
	 */
	#[DataProvider('provideDbConfig')]
	public function testRoutesExportListsTheServiceByName(DbTestConfig $config): void
	{
		$proc = self::getProject($config)->oz('routes', 'export', '--json');
		$proc->mustRun();

		$answer = \json_decode($proc->getOutput(), true);

		self::assertIsArray($answer, $proc->getOutput());
		self::assertSame(0, $answer['error'] ?? null, $proc->getOutput());

		$routes = \array_column($answer['data']['routes'], null, 'name');

		self::assertSame(['GET'], $routes['countries.get_all']['methods'] ?? null);
		self::assertSame('/countries', $routes['countries.get_all']['path']);

		$get_one = $routes['countries.get_one'] ?? [];
		$key     = $get_one['params'][0]['name'] ?? '';

		self::assertNotSame('', $key);
		self::assertSame('/countries/:' . $key, $get_one['path']);
	}

	#[DataProvider('provideDbConfig')]
	public function testServiceIsRegisteredInRoutesSettings(DbTestConfig $config): void
	{
		// oz services generate calls Settings::set('oz.routes.api', ..., false)
		// which writes to the source settings directory (app/settings/).
		$settingsFile = self::getProject($config)->getPath() . '/app/settings/oz.routes.api.php';
		self::assertFileExists($settingsFile, 'oz.routes.api.php must be written by services generate.');

		$settings = require $settingsFile;
		self::assertIsArray($settings);

		// At least one entry that references our service class should be present.
		$found = false;

		foreach (\array_keys($settings) as $key) {
			if (\str_ends_with((string) $key, self::SERVICE_CLASS)) {
				$found = true;

				break;
			}
		}
		self::assertTrue($found, self::SERVICE_CLASS . ' must appear in oz.routes.api settings.');
	}

	#[DataProvider('provideDbConfig')]
	public function testGenerateWithoutOverrideFails(DbTestConfig $config): void
	{
		// File already exists from testGenerateExitsCleanly; without --override it must fail.
		$proc = self::getProject($config)->oz(
			'services',
			'generate',
			'--table=' . self::TABLE,
			'--class=' . self::SERVICE_CLASS,
			'--base-path=/countries',
		);
		$proc->run();
		self::assertNotSame(0, $proc->getExitCode(), 'Re-generating without --override must fail when file exists.');
	}

	#[DataProvider('provideDbConfig')]
	public function testGenerateWithOverrideSucceeds(DbTestConfig $config): void
	{
		$proj = self::getProject($config);
		$proc = $proj->oz(
			'services',
			'generate',
			'--table=' . self::TABLE,
			'--class=' . self::SERVICE_CLASS,
			'--base-path=/countries',
			'--override',
		);
		$proc->mustRun();
		self::assertSame(0, $proc->getExitCode(), $proc->getErrorOutput());

		// File must still be valid PHP after the overwrite.
		$file = $proj->getPath() . '/app/Services/' . self::SERVICE_CLASS . '.php';
		$lint = new Process([\PHP_BINARY, '-l', $file]);
		$lint->run();
		self::assertSame(0, $lint->getExitCode(), $lint->getOutput());
	}

	#[DataProvider('provideDbConfig')]
	public function testGenerateForNonExistentTableFails(DbTestConfig $config): void
	{
		$proc = self::getProject($config)->oz(
			'services',
			'generate',
			'--table=no_such_table_xyz',
			'--base-path=/nope',
		);
		$proc->run();
		self::assertNotSame(0, $proc->getExitCode(), 'Generate for a non-existent table must exit with an error.');
	}

	// -------------------------------------------------------------------------
	// Data provider
	// -------------------------------------------------------------------------

	/**
	 * A service a scope registers alone is in that scope's exports and nowhere else: the routes and
	 * the services are read as the scope `--scope` names has them, the root scope's otherwise.
	 */
	#[DataProvider('provideDbConfig')]
	public function testExportsReadTheScopeNamed(DbTestConfig $config): void
	{
		$proj     = self::getProject($config);
		$settings = require $proj->getPath() . '/app/settings/oz.routes.api.php';
		$class    = '';

		foreach (\array_keys($settings) as $key) {
			if (\str_ends_with((string) $key, self::SERVICE_CLASS)) {
				$class = (string) $key;
			}
		}

		self::assertNotSame('', $class);

		// Moved from the project's settings to the `api` scope's alone.
		$proj->oz('settings', 'unset', '--group=oz.routes.api', '--key=' . $class, '--source')->mustRun();
		$proj->oz('settings', 'set', '--scope=api', '--group=oz.routes.api', '--key=' . $class, '--value=true', '--source')
			->mustRun();

		try {
			self::assertNotContains('countries.get_all', self::exported($proj, 'routes', 'name'));
			self::assertNotContains('countries', self::exported($proj, 'services', 'name'));
			self::assertContains('countries.get_all', self::exported($proj, 'routes', 'name', '--scope=api'));
			self::assertContains('countries', self::exported($proj, 'services', 'name', '--scope=api'));
		} finally {
			$proj->oz('settings', 'unset', '--scope=api', '--group=oz.routes.api', '--key=' . $class, '--source')
				->mustRun();
			$proj->oz('settings', 'set', '--group=oz.routes.api', '--key=' . $class, '--value=true', '--source')
				->mustRun();
		}
	}

	/**
	 * Provides one entry per DB type that is currently configured.
	 * The 'svcgen' tag ensures the SQLite file path is unique to this
	 * test class and does not collide with other DB test classes.
	 *
	 * @return array<string, array{DbTestConfig}>
	 */
	public static function provideDbConfig(): iterable
	{
		return DbTestConfig::allConfigured('svcgen');
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * One column of what `oz <what> export --json` lists, with the options given.
	 *
	 * @return list<mixed>
	 */
	private static function exported(
		OZTestProject $proj,
		string $what,
		string $column,
		string ...$options
	): array
	{
		$proc = $proj->oz($what, 'export', '--json', ...$options);
		$proc->mustRun();

		$answer = \json_decode($proc->getOutput(), true);

		self::assertIsArray($answer, $proc->getOutput());

		$list = $answer['data'][$what] ?? null;

		self::assertIsArray($list, $proc->getOutput());

		return \array_column($list, $column);
	}

	/**
	 * Returns the project for the given RDBMS.
	 * Fails the test if the project was not yet initialized (i.e. testGenerateExitsCleanly
	 * did not run / failed before storing the project).
	 */
	private static function getProject(DbTestConfig $config): OZTestProject
	{
		$rdbms = $config->rdbms;

		if (!isset(self::$projects[$rdbms])) {
			self::fail(\sprintf(
				'Project for %s is not initialized. Did testGenerateExitsCleanly pass?',
				$rdbms,
			));
		}

		return self::$projects[$rdbms];
	}
}
