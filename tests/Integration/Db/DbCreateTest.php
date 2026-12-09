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

namespace OZONE\Tests\Integration\Db;

use OZONE\Core\Cli\Cmd\DbCmd;
use OZONE\Core\Testing\DbTestConfig;
use OZONE\Core\Testing\OZTestProject;
use OZONE\Core\Utils\Env;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `oz db create` against the real servers: a project's database and its own user made by the
 * server's administrator, written to the project's `.env`, and reachable by that user alone.
 */
#[CoversNothing]
final class DbCreateTest extends TestCase
{
	/**
	 * Made on the server, written to `.env`, reached by the user it made, who can build tables
	 * there; asked again, refused; and the password is in `.env` only, never in what it answers.
	 */
	#[DataProvider('provideServers')]
	public function testAServerDatabaseIsMadeWithAUserOfItsOwn(DbTestConfig $server): void
	{
		$proj  = OZTestProject::create('db-create-' . $server->rdbms, shared: true, fresh: true);
		$name  = 'oz_made_' . \getmypid();
		$admin = $server->admin();

		[$admin_user, $admin_pass] = $server->adminCredentials();

		try {
			$create = $proj->oz(
				'db',
				'create',
				'--rdbms=' . $server->rdbms,
				'--host=' . $server->host,
				'--port=' . $server->port,
				'--name=' . $name,
				'--json'
			);
			$create->setEnv([DbCmd::ADMIN_USER => $admin_user, DbCmd::ADMIN_PASS => $admin_pass]);
			$create->mustRun();

			$answer = \json_decode($create->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
			$env    = new Env($proj->getPath() . \DIRECTORY_SEPARATOR . '.env');
			$pass   = (string) $env->get('OZ_DB_PASS');

			self::assertSame(
				['rdbms' => $server->rdbms, 'host' => $server->host, 'port' => $server->port, 'name' => $name, 'user' => $name],
				$answer['data'] ?? null
			);
			self::assertSame($server->rdbms, $env->get('OZ_DB_RDBMS'));
			self::assertSame($name, $env->get('OZ_DB_NAME'));
			self::assertSame($name, $env->get('OZ_DB_USER'));
			self::assertGreaterThanOrEqual(32, \strlen($pass));
			self::assertStringNotContainsString($pass, $create->getOutput() . $create->getErrorOutput());
			self::assertTrue($admin->databaseExists($name));
			self::assertTrue($admin->userExists($name));

			// The user it made reaches its database, and may build in it.
			$dsn = 'mysql' === $server->rdbms
				? \sprintf('mysql:host=%s;port=%d;dbname=%s', $server->host, $server->port, $name)
				: \sprintf('pgsql:host=%s;port=%d;dbname=%s', $server->host, $server->port, $name);
			$own = new PDO($dsn, $name, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
			$own->exec('CREATE TABLE made (id INT PRIMARY KEY)');
			$own->exec('INSERT INTO made (id) VALUES (1)');
			self::assertSame(1, (int) $own->query('SELECT COUNT(*) FROM made')->fetchColumn());
			$own = null;

			// Asked again, it never takes over what exists, and leaves it as it was.
			$again = $proj->oz('db', 'create', '--rdbms=' . $server->rdbms, '--host=' . $server->host, '--port=' . $server->port, '--name=' . $name);
			$again->setEnv([DbCmd::ADMIN_USER => $admin_user, DbCmd::ADMIN_PASS => $admin_pass]);
			$again->run();

			self::assertNotSame(0, $again->getExitCode());
			self::assertStringContainsString(\sprintf('The database "%s" exists already', $name), $again->getOutput() . $again->getErrorOutput());
			self::assertSame($pass, new Env($proj->getPath() . \DIRECTORY_SEPARATOR . '.env')->get('OZ_DB_PASS'));
		} finally {
			$admin->dropDatabase($name);
			$admin->dropUser($name);
			$proj->destroy();
		}
	}

	/**
	 * Without the administrator in the environment a server database is refused, saying which
	 * variables to set, and nothing is made.
	 */
	#[DataProvider('provideServers')]
	public function testAServerDatabaseNeedsItsAdministrator(DbTestConfig $server): void
	{
		$proj = OZTestProject::create('db-create-noadmin-' . $server->rdbms, shared: true, fresh: true);
		$name = 'oz_unmade_' . \getmypid();

		try {
			$create = $proj->oz('db', 'create', '--rdbms=' . $server->rdbms, '--host=' . $server->host, '--name=' . $name);
			$create->setEnv([DbCmd::ADMIN_USER => '', DbCmd::ADMIN_PASS => '']);
			$create->run();

			self::assertNotSame(0, $create->getExitCode());
			self::assertStringContainsString(DbCmd::ADMIN_USER, $create->getOutput() . $create->getErrorOutput());
			self::assertFalse($server->admin()->databaseExists($name));
		} finally {
			$proj->destroy();
		}
	}

	/**
	 * SQLite: a file under the project's `data/`, written to `.env`, with no user and no password,
	 * and a project that migrates into it.
	 */
	public function testASqliteDatabaseIsAFileOfTheProject(): void
	{
		$proj = OZTestProject::create('db-create-sqlite', shared: true, fresh: true);

		try {
			$proj->oz('db', 'create', '--rdbms=sqlite', '--name=made')->mustRun();

			$env  = new Env($proj->getPath() . \DIRECTORY_SEPARATOR . '.env');
			$file = $proj->getPath() . \DIRECTORY_SEPARATOR . 'data' . \DIRECTORY_SEPARATOR . 'made.sqlite';

			self::assertFileExists($file);
			self::assertSame('sqlite', $env->get('OZ_DB_RDBMS'));
			self::assertSame($file, $env->get('OZ_DB_HOST'));
			self::assertSame('', (string) $env->get('OZ_DB_PASS'));

			$proj->oz('db', 'build', '--build-all', '--class-only')->mustRun();
			$proj->oz('migrations', 'create', '--force', '--label=initial')->mustRun();
			$proj->oz('migrations', 'run', '--skip-backup')->mustRun();

			self::assertGreaterThan(0, \filesize($file));

			$again = $proj->oz('db', 'create', '--rdbms=sqlite', '--name=made');
			$again->run();

			self::assertNotSame(0, $again->getExitCode());
			self::assertStringContainsString('exists already', $again->getOutput() . $again->getErrorOutput());
		} finally {
			$proj->destroy();
		}
	}

	/**
	 * A database's name made of a project's.
	 */
	public function testADatabaseNameIsMadeOfTheProjectsName(): void
	{
		self::assertSame('salon_bookings', DbCmd::databaseNameOf('Salon bookings'));
		self::assertSame('_2026_shop', DbCmd::databaseNameOf('2026 shop!'));
		self::assertSame('project', DbCmd::databaseNameOf('***'));
		self::assertSame(63, \strlen(DbCmd::databaseNameOf(\str_repeat('a', 80))));
	}

	/**
	 * The servers configured for the tests.
	 *
	 * @return array<string, array{DbTestConfig}>
	 */
	public static function provideServers(): iterable
	{
		return \array_filter(
			DbTestConfig::allConfigured('create'),
			static fn (array $config): bool => !$config[0]->isSQLite()
		);
	}
}
