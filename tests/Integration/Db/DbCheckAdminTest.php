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
use PDOException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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
	 * A user given one database, as a provider hands one out, proves it may make its tables and
	 * leaves none; one who may only read it is refused at the table; and a database it was not
	 * given is refused at the connection.
	 */
	#[DataProvider('provideServers')]
	public function testAUserGivenOneDatabaseProvesItsTables(DbTestConfig $server): void
	{
		// Random: a container's process id is the same every run.
		$name  = 'oz_given_' . \bin2hex(\random_bytes(4));
		$pass  = \bin2hex(\random_bytes(12));
		$admin = $server->admin();
		$pdo   = self::adminPdo($server);

		$admin->createOwned($name, $name, $pass);

		$given = $reader = null;

		try {
			$given = DatabaseAdmin::connect($server->rdbms, $server->host, $server->port, $name, $pass, $name);

			self::assertSame($name, $given->database);
			$given->proveTables();
			self::assertSame([], self::tablesOf($server, $name));

			// Read only: the same user, left only reading the database. On PostgreSQL that is the
			// database handed to the administrator, whose public schema then follows it.
			if ($server->isMySQL()) {
				$pdo->exec(\sprintf('REVOKE ALL PRIVILEGES ON `%1$s`.* FROM \'%1$s\'@\'%%\'', $name));
				$pdo->exec(\sprintf('GRANT SELECT ON `%1$s`.* TO \'%1$s\'@\'%%\'', $name));
			} else {
				$pdo->exec(\sprintf('ALTER DATABASE "%s" OWNER TO "%s"', $name, $server->adminCredentials()[0]));
			}

			$reader = DatabaseAdmin::connect($server->rdbms, $server->host, $server->port, $name, $pass, $name);

			try {
				$reader->proveTables();
				self::fail('A user who may only read was let make a table.');
			} catch (RuntimeException $e) {
				self::assertStringContainsString('could not create a table', $e->getMessage());
			}

			self::assertSame([], self::tablesOf($server, $name));

			$this->expectException(PDOException::class);
			DatabaseAdmin::connect($server->rdbms, $server->host, $server->port, $name, $pass, $name . '_not');
		} finally {
			// PostgreSQL drops no database a session is still in.
			$given = $reader = null;
			$admin->dropDatabase($name);
			$admin->dropUser($name);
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
	 * The tables a check left in a database.
	 *
	 * @return list<string>
	 */
	private static function tablesOf(DbTestConfig $server, string $database): array
	{
		$statement = self::adminPdo($server, $database)->prepare($server->isMySQL()
			? 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?'
			: 'SELECT tablename FROM pg_tables WHERE schemaname = \'public\' AND current_database() = ?');
		$statement->execute([$database]);

		/** @var list<string> */
		return $statement->fetchAll(PDO::FETCH_COLUMN);
	}

	/**
	 * A connection as the server's administrator, for what the tests set up beside the command.
	 */
	private static function adminPdo(DbTestConfig $server, string $database = 'postgres'): PDO
	{
		[$user, $pass] = $server->adminCredentials();

		$dsn = $server->isMySQL()
			? \sprintf('mysql:host=%s;port=%d', $server->host, $server->port)
			: \sprintf('pgsql:host=%s;port=%d;dbname=%s', $server->host, $server->port, $database);

		return new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	}
}
