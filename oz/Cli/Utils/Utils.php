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

namespace OZONE\Core\Cli\Utils;

use Gobl\DBAL\Table;
use Gobl\DBAL\Types\TypeBool;
use Kli\KliOption;
use Kli\Types\KliTypeBool;
use Kli\Types\KliTypeString;
use OZONE\Core\App\AbstractApp;
use OZONE\Core\App\Interfaces\AppInterface;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\FS\FS;
use Throwable;

/**
 * Class Utils.
 *
 * @internal
 */
final class Utils
{
	/**
	 * Checks if provided folder is an ozone project root directory.
	 * If provided folder is null, it will use current working directory.
	 */
	public static function isProjectFolder(?string $folder = null): ?string
	{
		if (empty($folder)) {
			$folder = \getcwd();
		}

		$fm   = FS::from($folder);
		$path = $fm->resolve('app/app.php');

		return $fm->filter()
			->isFile()
			->check($path) ? $path : null;
	}

	/**
	 * Checks if a project is loaded.
	 */
	public static function isProjectLoaded(): bool
	{
		return null !== self::tryGetProjectApp();
	}

	/**
	 * Checks if a port is open.
	 *
	 * @psalm-suppress InvalidArgument
	 */
	public static function isPortOpen(int $port, string $host = '127.0.0.1'): bool
	{
		// disable error reporting
		\set_error_handler(static fn () => null);
		$open = false;
		$fp   = \fsockopen($host, $port, $errno, $err_str, 1);
		if ($fp) {
			\fclose($fp);

			$open = true;
		}
		\restore_error_handler();

		return $open;
	}

	/**
	 * Returns an open port in a range.
	 *
	 * @param int[]       $favorites favorite ports
	 * @param null|string $host      the host
	 * @param null|int    $start     start port
	 * @param null|int    $end       end port
	 */
	public static function getOpenPort(
		array $favorites = [],
		?string $host = '127.0.0.1',
		?int $start = 3000,
		?int $end = 9000,
	): ?int {
		// A null means "no preference", which is what each parameter's own default says: read that
		// way, `null` for the first port no longer scanned from port 1, where a port below 1024
		// needs privileges this process does not have.
		$host ??= '127.0.0.1';

		$start = \max(1, $start ?? 3000);
		$end   = \min(65535, $end ?? 9000);

		$checked = [];
		// check for favorites ports first
		foreach ($favorites as $port) {
			$checked[$port] = true;
			if (!self::isPortOpen($port, $host)) {
				return $port;
			}
		}

		// check if port in range is open
		/** @var int[] $ports */
		$ports = \range($start, $end);

		foreach ($ports as $port) {
			if (!(!isset($checked[$port]) && !self::isPortOpen($port, $host))) {
				continue;
			}

			return $port;
		}

		return null;
	}

	/**
	 * Checks if a project is loaded and returns the app instance.
	 */
	public static function tryGetProjectApp(): ?AppInterface
	{
		static $app = null;

		/** @var bool $loading */
		static $loading = false;

		if (!$loading && null === $app && \defined('OZ_APP_DIR') && \file_exists($app_file = OZ_APP_DIR . 'app.php')) {
			// The memo is written once the file has returned, so a nested call used to run
			// `app/app.php` a second time: a redeclaration fatal where it declares a named class,
			// and a second app instance where it does not.
			$loading = true;

			try {
				$return = require $app_file;
			} finally {
				$loading = false;
			}

			if (!$return instanceof AppInterface) {
				throw new RuntimeException(
					\sprintf(
						'Invalid app instance in "%s", found "%s" while expecting "%s".',
						$app_file,
						\gettype($return),
						AppInterface::class
					)
				);
			}

			$app = $return;
		} elseif (\file_exists(OZ_PROJECT_DIR . 'oz/OZone.php')) {
			// we are in ozone source folder
			$app = new class extends AbstractApp {};
		}

		return $app;
	}

	/**
	 * Asserts that a project is loaded.
	 */
	public static function assertProjectLoaded(): void
	{
		if (!self::tryGetProjectApp()) {
			throw new RuntimeException(
				\sprintf(
					'There is no ozone project in "%s".'
						. \PHP_EOL . 'Are you in project root folder?',
					\getcwd()
				)
			);
		}
	}

	/**
	 * Asserts that we are in a project folder with database access.
	 */
	public static function assertDatabaseAccess(): void
	{
		try {
			self::assertProjectLoaded();

			// we get connection to make sure that
			// we have access to the database
			// will throw error when something went wrong
			db()->getConnection();
		} catch (Throwable $t) {
			throw new RuntimeException('Unable to access database.', null, $t);
		}
	}

	/**
	 * Builds cli options from a table.
	 *
	 * Auto-incremented and soft-delete columns are left out (the ORM manages them). A private column
	 * is offered: the command line is an administrator on the server, and an entity's own save may
	 * write it. An option is required only when its column is not nullable and has no default, and
	 * bool columns take `true` / `false`, `1` / `0` or `yes` / `no`.
	 *
	 * `$includes` and `$excludes` name columns by their full name. With `$short_names`, each option
	 * is named by its column's name without the table's prefix (`email` and not `user_email`), so the
	 * same options fit every table built with the same columns under another prefix.
	 *
	 * @return KliOption[]
	 */
	public static function buildTableCliOptions(
		Table $table,
		array $includes = [],
		array $excludes = [],
		bool $short_names = false
	): array {
		$options = [];

		if ($table->isSoftDeletable()) {
			$excludes[] = $table->getColumnOrFail(Table::COLUMN_SOFT_DELETED)->getFullName();
			$excludes[] = $table->getColumnOrFail(Table::COLUMN_SOFT_DELETED_AT)->getFullName();
		}

		foreach ($table->getColumns() as $column) {
			$name = $column->getFullName();
			if (!empty($includes) && !\in_array($name, $includes, true)) {
				continue;
			}
			if (\in_array($name, $excludes, true)) {
				continue;
			}

			$db_type = $column->getType();

			if ($db_type->isAutoIncremented()) {
				continue;
			}

			$name   = $short_names ? $column->getName() : $name;
			$option = new KliOption($name);

			if ($db_type instanceof TypeBool || $db_type->getBaseType() instanceof TypeBool) {
				// The column only takes real booleans: Kli parses the command line ones.
				$kli_type = new KliTypeBool();
			} else {
				$kli_type = new KliTypeString();

				// Kli's validator answers whether the value is taken, and its truth is all kli reads:
				// the column's clean value is no answer, as a column taking '' or '0' cleans it to a
				// falsy one. The column's own refusal is thrown, with its reason.
				$kli_type->validator(static fn (string $value): bool => $db_type->validate($value)->isValid());
			}

			$option->type($kli_type)
				->prompt(true, $name);

			if ($db_type->hasDefault()) {
				$kli_type->def($db_type->getDefault());
			} elseif (!$db_type->isNullable()) {
				$option->required();
			}

			$options[$name] = $option;
		}

		return $options;
	}

	/**
	 * A comma-separated option value as a list, each item trimmed and the blank ones dropped.
	 *
	 * @return list<string>
	 */
	public static function parseList(string $value): array
	{
		return \array_values(\array_filter(
			\array_map('trim', \explode(',', $value)),
			static fn (string $v): bool => '' !== $v
		));
	}
}
