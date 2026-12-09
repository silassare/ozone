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
use PDO;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * A database server as its administrator reaches it: what only an administrator may do, which is
 * making a database, a user and the grant between them, and taking them away again.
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

	/** What the names of {@see self::proveRights()}'s throwaway database and user start with. */
	public const string CHECK_PREFIX = 'oz_check_';

	private function __construct(private readonly PDO $pdo, public readonly string $type) {}

	/**
	 * Connects as the administrator, to the server rather than to a database of it.
	 */
	public static function connect(
		string $type,
		string $host,
		int $port,
		string $user,
		#[SensitiveParameter]
		string $pass
	): self {
		if (!\in_array($type, self::TYPES, true)) {
			throw new InvalidArgumentException(\sprintf(
				'"%s" is not a database server type; one of %s.',
				$type,
				\implode(', ', self::TYPES)
			));
		}

		$port = $port > 0 ? $port : self::DEFAULT_PORTS[$type];
		$dsn  = MySQL::NAME === $type
			? \sprintf('mysql:host=%s;port=%d', $host, $port)
			// PostgreSQL connects to a database always: `postgres` is the one every server has.
			: \sprintf('pgsql:host=%s;port=%d;dbname=postgres', $host, $port);

		return new self(new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]), $type);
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

	public function dropDatabase(string $name): void
	{
		$this->pdo->exec(\sprintf(
			MySQL::NAME === $this->type ? 'DROP DATABASE IF EXISTS `%s`' : 'DROP DATABASE IF EXISTS "%s"',
			self::name($name)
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
