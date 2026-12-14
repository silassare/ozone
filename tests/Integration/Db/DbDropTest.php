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
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * `oz db drop` against the real servers: what `oz db create` made taken away, its user with it,
 * and every refusal leaving the database as it was.
 *
 * @internal
 */
#[CoversNothing]
final class DbDropTest extends TestCase
{
	/**
	 * Made by `create`, which writes it to the project's `.env`: so it is the project's own, and
	 * dropped with --force, the database and its user both.
	 */
	#[DataProvider('provideServers')]
	public function testAServerDatabaseCreateMadeIsDroppedWithItsUser(DbTestConfig $server): void
	{
		$proj  = OZTestProject::create('db-drop-' . $server->rdbms, shared: true, fresh: true);
		$name  = 'oz_drop_' . \getmypid();
		$admin = $server->admin();

		try {
			self::ozOn($proj, $server, 'create', '--name=' . $name)->mustRun();

			self::assertTrue($admin->databaseExists($name));

			$drop = self::ozOn($proj, $server, 'drop', '--name=' . $name, '--force', '--json');
			$drop->mustRun();

			$answer = \json_decode($drop->getOutput(), true, 512, \JSON_THROW_ON_ERROR);

			self::assertSame(0, $answer['error'] ?? null);
			self::assertSame(
				['rdbms' => $server->rdbms, 'host' => $server->host, 'port' => $server->port, 'name' => $name, 'user' => $name],
				$answer['data'] ?? null
			);
			self::assertFalse($admin->databaseExists($name));
			self::assertFalse($admin->userExists($name));
		} finally {
			$admin->dropDatabase($name);
			$admin->dropUser($name);
			$proj->destroy();
		}
	}

	/**
	 * A database that is not there is said to be missing, and the command fails: as `create` fails
	 * on one that is.
	 */
	#[DataProvider('provideServers')]
	public function testADatabaseThatDoesNotExistIsRefused(DbTestConfig $server): void
	{
		$proj = OZTestProject::create('db-drop-missing-' . $server->rdbms, shared: true, fresh: true);
		$name = 'oz_never_' . \getmypid();

		try {
			$drop = self::ozOn($proj, $server, 'drop', '--name=' . $name, '--json');
			$drop->run();

			$answer = \json_decode($drop->getOutput(), true, 512, \JSON_THROW_ON_ERROR);

			self::assertNotSame(0, $drop->getExitCode());
			self::assertSame(1, $answer['error'] ?? null);
			self::assertStringContainsString('does not exist', (string) ($answer['msg'] ?? ''));
		} finally {
			$proj->destroy();
		}
	}

	/**
	 * Without the administrator in the environment nothing is dropped, and it says what to set.
	 */
	#[DataProvider('provideServers')]
	public function testAServerDropNeedsItsAdministrator(DbTestConfig $server): void
	{
		$proj  = OZTestProject::create('db-drop-noadmin-' . $server->rdbms, shared: true, fresh: true);
		$name  = 'oz_kept_' . \getmypid();
		$admin = $server->admin();

		try {
			$admin->createDatabase($name);

			$drop = $proj->oz('db', 'drop', '--rdbms=' . $server->rdbms, '--host=' . $server->host, '--port=' . $server->port, '--name=' . $name);
			$drop->setEnv([DbCmd::ADMIN_USER => '', DbCmd::ADMIN_PASS => '']);
			$drop->run();

			self::assertNotSame(0, $drop->getExitCode());
			self::assertStringContainsString(DbCmd::ADMIN_USER, $drop->getOutput() . $drop->getErrorOutput());
			self::assertTrue($admin->databaseExists($name));
		} finally {
			$admin->dropDatabase($name);
			$proj->destroy();
		}
	}

	/**
	 * SQLite: the file `create` made is the project's own, kept without --force, removed with it.
	 */
	public function testTheProjectsOwnDatabaseIsKeptWithoutForceThenDropped(): void
	{
		$proj = OZTestProject::create('db-drop-sqlite', shared: true, fresh: true);
		$file = $proj->getPath() . \DIRECTORY_SEPARATOR . 'data' . \DIRECTORY_SEPARATOR . 'dropped.sqlite';

		try {
			$proj->oz('db', 'create', '--rdbms=sqlite', '--name=dropped')->mustRun();

			self::assertFileExists($file);

			$kept = $proj->oz('db', 'drop', '--rdbms=sqlite', '--name=dropped');
			$kept->run();

			self::assertNotSame(0, $kept->getExitCode());
			self::assertStringContainsString('--force', $kept->getOutput() . $kept->getErrorOutput());
			self::assertFileExists($file);

			$drop = $proj->oz('db', 'drop', '--rdbms=sqlite', '--name=dropped', '--force', '--json');
			$drop->mustRun();

			$answer = \json_decode($drop->getOutput(), true, 512, \JSON_THROW_ON_ERROR);

			self::assertSame(['rdbms' => 'sqlite', 'host' => $file, 'port' => 0, 'name' => 'dropped', 'user' => ''], $answer['data'] ?? null);
			self::assertFileDoesNotExist($file);
		} finally {
			$proj->destroy();
		}
	}

	/**
	 * A name `create` would refuse is refused before anything is reached.
	 */
	public function testANameCreateWouldRefuseIsRefused(): void
	{
		$proj = OZTestProject::create('db-drop-badname', shared: true, fresh: true);

		try {
			$drop = $proj->oz('db', 'drop', '--rdbms=sqlite', '--name=x;DROP', '--force');
			$drop->run();

			self::assertNotSame(0, $drop->getExitCode());
			self::assertStringContainsString('is not a database or user name', $drop->getOutput() . $drop->getErrorOutput());
		} finally {
			$proj->destroy();
		}
	}

	/**
	 * The servers configured for the tests.
	 *
	 * @return array<string, array{DbTestConfig}>
	 */
	public static function provideServers(): iterable
	{
		return \array_filter(
			DbTestConfig::allConfigured('drop'),
			static fn (array $config): bool => !$config[0]->isSQLite()
		);
	}

	/**
	 * `oz db <action>` on a server, its administrator in the environment.
	 */
	private static function ozOn(OZTestProject $proj, DbTestConfig $server, string $action, string ...$more): Process
	{
		[$admin_user, $admin_pass] = $server->adminCredentials();

		$run = $proj->oz(
			'db',
			$action,
			'--rdbms=' . $server->rdbms,
			'--host=' . $server->host,
			'--port=' . $server->port,
			...$more
		);
		$run->setEnv([DbCmd::ADMIN_USER => $admin_user, DbCmd::ADMIN_PASS => $admin_pass]);

		return $run;
	}
}
