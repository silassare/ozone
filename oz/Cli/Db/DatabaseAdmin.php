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

use Gobl\DBAL\Drivers\MySQL\MySQL;
use Gobl\DBAL\Drivers\PostgreSQL\PostgreSQL;
use InvalidArgumentException;
use LogicException;
use PDO;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * A database server as its administrator reaches it: what only an administrator may do, which is
 * making a database, a user and the grant between them, and taking them away again. Or one database
 * as the user it was given to reaches it, which can only prove it may make its tables.
 *
 * MySQL and PostgreSQL; SQLite has no server, and a database there is a file. Every name is checked
 * against {@see self::IDENTIFIER} before it is written into a statement, since a name cannot be bound
 * as a parameter: what passes is a plain identifier, safe to quote. A password is always quoted by
 * the driver.
 */
final class DatabaseAdmin
{
	/** The server types an administrator is reached on. */
	public const array TYPES = [MySQL::NAME, PostgreSQL::NAME];

	/**
	 * A database's or a user's name both servers accept unquoted, at the length both keep (PostgreSQL
	 * truncates past 63 bytes; MySQL stops a database's name at 64).
	 */
	public const string IDENTIFIER = '~^[A-Za-z_][A-Za-z0-9_]{0,62}$~';

	/** The longest user name MySQL keeps. */
	public const int MYSQL_USER_MAX = 32;

	/** The port each server listens on unless told otherwise. */
	public const array DEFAULT_PORTS = [MySQL::NAME => 3306, PostgreSQL::NAME => 5432];

	/** What the names of {@see self::proveRights()}'s and {@see self::proveTables()}'s throwaways start with. */
	public const string CHECK_PREFIX = 'oz_check_';

	/** How long a connection is waited for, in seconds, unless told otherwise. */
	public const int CONNECT_TIMEOUT = 10;

	private function __construct(
		private readonly PDO $pdo,
		public readonly string $type,
		public readonly ?string $database = null
	) {}

	/**
	 * Connects as the administrator, to the server rather than to a database of it; or, given a
	 * database, to that database as the user it was given to.
	 *
	 * @param null|string $database the database to connect to: none for the server's administrator
	 * @param int         $timeout  how long the connection is waited for, in seconds
	 */
	public static function connect(
		string $type,
		string $host,
		int $port,
		string $user,
		#[SensitiveParameter]
		string $pass,
		?string $database = null,
		int $timeout = self::CONNECT_TIMEOUT
	): self {
		if (!\in_array($type, self::TYPES, true)) {
			throw new InvalidArgumentException(\sprintf(
				'"%s" is not a database server type; one of %s.',
				$type,
				\implode(', ', self::TYPES)
			));
		}

		$port = $port > 0 ? $port : self::DEFAULT_PORTS[$type];
		$name = null === $database ? null : self::name($database);
		$dsn  = MySQL::NAME === $type
			? \sprintf('mysql:host=%s;port=%d%s', $host, $port, null === $name ? '' : ';dbname=' . $name)
			// PostgreSQL connects to a database always: `postgres` is the one every server has.
			: \sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port, $name ?? 'postgres');

		return new self(new PDO($dsn, $user, $pass, [
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_TIMEOUT => \max(1, $timeout),
		]), $type, $name);
	}

	public function databaseExists(string $name): bool
	{
		$sql = MySQL::NAME === $this->type
			? 'SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?'
			: 'SELECT 1 FROM pg_database WHERE datname = ?';

		return $this->exists($sql, self::name($name));
	}

	public function userExists(string $user): bool
	{
		$sql = MySQL::NAME === $this->type
			? 'SELECT 1 FROM mysql.user WHERE User = ?'
			: 'SELECT 1 FROM pg_roles WHERE rolname = ?';

		return $this->exists($sql, $this->userName($user));
	}

	/**
	 * Makes a database, in UTF-8: on PostgreSQL owned by the given user where there is one, which
	 * is what lets that user create tables in it (its `public` schema belongs to the database's
	 * owner since PostgreSQL 15).
	 */
	public function createDatabase(string $name, ?string $owner = null): void
	{
		$name = self::name($name);

		if (MySQL::NAME === $this->type) {
			$this->pdo->exec(\sprintf(
				'CREATE DATABASE `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
				$name
			));

			return;
		}

		$this->pdo->exec(\sprintf(
			'CREATE DATABASE "%s" ENCODING \'UTF8\' TEMPLATE template0%s',
			$name,
			null === $owner ? '' : \sprintf(' OWNER "%s"', $this->userName($owner))
		));
	}

	/**
	 * Drops a database. PostgreSQL refuses one that has sessions open on it: `$end_sessions` ends
	 * them first (`WITH (FORCE)`, PostgreSQL 13 and later), for a database the caller knows to be
	 * its own and means to drop all the same. MySQL drops it whoever is connected.
	 */
	public function dropDatabase(string $name, bool $end_sessions = false): void
	{
		$this->pdo->exec(\sprintf(
			MySQL::NAME === $this->type ? 'DROP DATABASE IF EXISTS `%s`' : 'DROP DATABASE IF EXISTS "%s"%s',
			self::name($name),
			$end_sessions ? ' WITH (FORCE)' : ''
		));
	}

	/**
	 * Makes a user who signs in with that password: on MySQL from any host, as a project's backend
	 * may run in a container beside the server rather than on it.
	 */
	public function createUser(string $user, #[SensitiveParameter] string $pass): void
	{
		$user = $this->userName($user);

		$this->pdo->exec(\sprintf(
			MySQL::NAME === $this->type
				? 'CREATE USER \'%s\'@\'%%\' IDENTIFIED BY %s'
				: 'CREATE ROLE "%s" LOGIN PASSWORD %s',
			$user,
			$this->pdo->quote($pass)
		));
	}

	public function dropUser(string $user): void
	{
		$this->pdo->exec(\sprintf(
			MySQL::NAME === $this->type ? 'DROP USER IF EXISTS \'%s\'@\'%%\'' : 'DROP ROLE IF EXISTS "%s"',
			$this->userName($user)
		));
	}

	/**
	 * Gives a user everything on a database: what a project's own migrations need of it.
	 */
	public function grantAll(string $name, string $user): void
	{
		$this->pdo->exec(\sprintf(
			MySQL::NAME === $this->type
				? 'GRANT ALL PRIVILEGES ON `%s`.* TO \'%s\'@\'%%\''
				: 'GRANT ALL PRIVILEGES ON DATABASE "%s" TO "%s"',
			self::name($name),
			$this->userName($user)
		));
	}

	/**
	 * Makes a user, a database it owns and the grant between them, or nothing: a failure part way
	 * takes back what was made, in the reverse order and each on its own, since the database may hold
	 * the user, and then names the step that failed.
	 *
	 * @throws RuntimeException naming the step that failed, the server's error as its previous
	 */
	public function createOwned(string $name, string $user, #[SensitiveParameter] string $pass): void
	{
		$steps = [
			'create the user'     => fn () => $this->createUser($user, $pass),
			'create the database' => fn () => $this->createDatabase($name, $user),
			'grant the user every right on the database' => fn () => $this->grantAll($name, $user),
		];

		foreach ($steps as $step => $run) {
			try {
				$run();
			} catch (Throwable $t) {
				foreach ([fn () => $this->dropDatabase($name), fn () => $this->dropUser($user)] as $undo) {
					try {
						$undo();
					} catch (Throwable) {
						// What could not be taken back is left for the error below to explain.
					}
				}

				throw new RuntimeException(\sprintf('The administrator could not %s: %s', $step, $t->getMessage()), 0, $t);
			}
		}
	}

	/**
	 * Proves the administrator can do what a project's database needs of it: makes a throwaway
	 * user and database with the grant between them, then takes both away. Nothing is left on the
	 * server either way.
	 *
	 * @throws RuntimeException naming the step that failed
	 */
	public function proveRights(): void
	{
		// Random, so two checks at once and a project's own names never meet.
		$name = self::CHECK_PREFIX . \bin2hex(\random_bytes(6));

		$this->createOwned($name, $name, \bin2hex(\random_bytes(24)));

		try {
			$this->dropDatabase($name);
			$this->dropUser($name);
		} catch (Throwable $t) {
			throw new RuntimeException(\sprintf(
				'The administrator made "%s" but could not take it away again: drop that database and user by hand. %s',
				$name,
				$t->getMessage()
			), 0, $t);
		}
	}

	/**
	 * Proves the user may do what a project's migrations do in the database it was connected to:
	 * makes a throwaway table, writes a row in it, changes it, then takes it away. Nothing is left in
	 * the database either way.
	 *
	 * @throws LogicException   connected to no database
	 * @throws RuntimeException naming the step that failed
	 */
	public function proveTables(): void
	{
		if (null === $this->database) {
			throw new LogicException('Connected to no database: there is no database to make a table in.');
		}

		// Random, so two checks at once and a project's own tables never meet.
		$table = self::CHECK_PREFIX . \bin2hex(\random_bytes(6));
		$q     = MySQL::NAME === $this->type ? '`%s`' : '"%s"';
		$name  = \sprintf($q, $table);
		$steps = [
			'create a table' => \sprintf('CREATE TABLE %s (id INT NOT NULL PRIMARY KEY)', $name),
			'write a row'    => \sprintf('INSERT INTO %s (id) VALUES (1)', $name),
			'alter a table'  => \sprintf('ALTER TABLE %s ADD COLUMN note VARCHAR(8) NULL', $name),
		];

		$failed = null;
		$made   = false;

		foreach ($steps as $step => $sql) {
			try {
				$this->pdo->exec($sql);
				$made = true;
			} catch (Throwable $t) {
				$failed = new RuntimeException(\sprintf('The user could not %s: %s', $step, $t->getMessage()), 0, $t);

				break;
			}
		}

		// Only a table made is taken away: MySQL refuses even `DROP ... IF EXISTS` without the right.
		try {
			$made && $this->pdo->exec(\sprintf('DROP TABLE %s', $name));
		} catch (Throwable $t) {
			throw new RuntimeException(\sprintf(
				'The user made the table "%s" but could not take it away again: drop it by hand. %s',
				$table,
				$t->getMessage()
			), 0, $failed ?? $t);
		}

		if (null !== $failed) {
			throw $failed;
		}
	}

	/**
	 * A name checked to be a plain identifier, or refused.
	 */
	public static function name(string $name): string
	{
		if (!\preg_match(self::IDENTIFIER, $name)) {
			throw new InvalidArgumentException(\sprintf(
				'"%s" is not a database or user name: letters, digits and underscores, 63 at most, not starting with a digit.',
				$name
			));
		}

		return $name;
	}

	/**
	 * A user's name checked as {@see self::name()}, and to fit MySQL's shorter limit there.
	 */
	private function userName(string $user): string
	{
		$user = self::name($user);

		if (MySQL::NAME === $this->type && \strlen($user) > self::MYSQL_USER_MAX) {
			throw new InvalidArgumentException(\sprintf(
				'"%s" is longer than the %d characters MySQL keeps of a user\'s name.',
				$user,
				self::MYSQL_USER_MAX
			));
		}

		return $user;
	}

	private function exists(string $sql, string $value): bool
	{
		$statement = $this->pdo->prepare($sql);
		$statement->execute([$value]);

		return false !== $statement->fetchColumn();
	}
}
