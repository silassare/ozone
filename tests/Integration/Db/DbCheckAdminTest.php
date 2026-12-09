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
use OZONE\Core\Cli\Db\DatabaseAdmin;
use OZONE\Core\Testing\DbTestConfig;
use OZONE\Core\Testing\OZTestProject;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `oz db check-admin` against the real servers: an administrator passes only by doing what a
 * project's database needs, a user who can do part of it is refused at the step it cannot do, and
 * nothing the check made is left on the server either way.
 */
#[CoversNothing]
final class DbCheckAdminTest extends TestCase
{
	/**
	 * The server's administrator passes, answers what it checked, and leaves nothing behind.
	 */
	#[DataProvider('provideServers')]
	public function testTheServersAdministratorPasses(DbTestConfig $server): void
	{
		$proj = OZTestProject::create('db-check-admin-' . $server->rdbms, shared: true, fresh: true);

		[$admin_user, $admin_pass] = $server->adminCredentials();

		try {
			$check = $proj->oz('db', 'check-admin', '--rdbms=' . $server->rdbms, '--host=' . $server->host, '--port=' . $server->port, '--json');
			$check->setEnv([DbCmd::ADMIN_USER => $admin_user, DbCmd::ADMIN_PASS => $admin_pass]);
			$check->mustRun();

			$answer = \json_decode($check->getOutput(), true, 512, \JSON_THROW_ON_ERROR);

			self::assertSame(
				['rdbms' => $server->rdbms, 'host' => $server->host, 'port' => $server->port, 'user' => $admin_user],
				$answer['data'] ?? null
			);
			self::assertSame([], self::leftovers($server));
		} finally {
			$proj->destroy();
		}
	}

	/**
	 * A user who may make users but not databases is refused at the database, and the user the
	 * check had made is taken back.
	 */
	#[DataProvider('provideServers')]
	public function testAPartialAdministratorIsRefusedAndLeavesNothing(DbTestConfig $server): void
	{
		$proj    = OZTestProject::create('db-check-partial-' . $server->rdbms, shared: true, fresh: true);
		$partial = 'oz_partial_' . \getmypid();
		$pass    = \bin2hex(\random_bytes(12));
		$pdo     = self::adminPdo($server);

		$pdo->exec($server->isMySQL()
			? \sprintf('CREATE USER \'%1$s\'@\'%%\' IDENTIFIED BY \'%2$s\'; GRANT CREATE USER ON *.* TO \'%1$s\'@\'%%\'', $partial, $pass)
			: \sprintf('CREATE ROLE "%s" LOGIN CREATEROLE PASSWORD \'%s\'', $partial, $pass));

		try {
			$check = $proj->oz('db', 'check-admin', '--rdbms=' . $server->rdbms, '--host=' . $server->host, '--port=' . $server->port);
			$check->setEnv([DbCmd::ADMIN_USER => $partial, DbCmd::ADMIN_PASS => $pass]);
			$check->run();

			self::assertNotSame(0, $check->getExitCode());
			self::assertStringContainsString('could not create the database', $check->getOutput() . $check->getErrorOutput());
			self::assertSame([], self::leftovers($server));
		} finally {
			$server->admin()->dropUser($partial);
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
			DbTestConfig::allConfigured('check-admin'),
			static fn (array $config): bool => !$config[0]->isSQLite()
		);
	}

	/**
	 * The databases and users a check left on the server.
	 *
	 * @return list<string>
	 */
	private static function leftovers(DbTestConfig $server): array
	{
		$like = DatabaseAdmin::CHECK_PREFIX . '%';
		$sql  = $server->isMySQL()
			? 'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME LIKE ? UNION ALL SELECT User FROM mysql.user WHERE User LIKE ?'
			: 'SELECT datname FROM pg_database WHERE datname LIKE ? UNION ALL SELECT rolname FROM pg_roles WHERE rolname LIKE ?';

		$statement = self::adminPdo($server)->prepare($sql);
		$statement->execute([$like, $like]);

		/** @var list<string> */
		return $statement->fetchAll(PDO::FETCH_COLUMN);
	}

	/**
	 * A connection as the server's administrator, for what the tests set up beside the command.
	 */
	private static function adminPdo(DbTestConfig $server): PDO
	{
		[$user, $pass] = $server->adminCredentials();

		$dsn = $server->isMySQL()
			? \sprintf('mysql:host=%s;port=%d', $server->host, $server->port)
			: \sprintf('pgsql:host=%s;port=%d;dbname=postgres', $server->host, $server->port);

		return new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	}
}
