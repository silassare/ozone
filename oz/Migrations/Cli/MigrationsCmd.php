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

namespace OZONE\Core\Migrations\Cli;

use Gobl\DBAL\Interfaces\MigrationInterface;
use Kli\Exceptions\KliException;
use Kli\KliArgs;
use Kli\Table\KliTableFormatter;
use Override;
use OZONE\Core\Cli\Cmd\DbCmd;
use OZONE\Core\Cli\Command;
use OZONE\Core\Cli\Utils\Utils;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Migrations\Migrations;
use OZONE\Core\Utils\Random;
use Throwable;

/**
 * Class MigrationsCmd.
 */
final class MigrationsCmd extends Command
{
	#[Override]
	protected function describe(): void
	{
		$this->description('Manage your project database migrations.');

		$create = $this->action('create', 'Create database migrations.')
			->handler($this->create(...));
		$create->option('force', 'f')
			->description('Force creation even if no changes is detected by the diff algorithm.')
			->bool();
		$create->option('label', 'l')
			->description('The migration label.')
			->required()
			->prompt(true, 'Enter migration label')
			->string()->def('Auto generated migration.');
		$create->option('replace-latest')
			->description('Write the latest migration again, a draft this database has not run, rather than follow it.')
			->bool()
			->def(false);

		$check = $this->action('check', 'Check database migrations.');

		self::withJsonSupport($check);

		$check->handler($this->check(...));

		$run = $this->action('run', 'Run database migrations.')
			->handler($this->run(...));
		$run->option('skip-backup')
			->description('Skip the database backup step before running migrations.')
			->bool()
			->def(false);

		$this->action('rollback', 'Rollback database migrations.')
			->handler($this->rollback(...))
			->option('to-version')
			->description('The migration version to rollback to.')
			->required()
			->number(0);
	}

	/**
	 * Creates migration file.
	 */
	private function create(KliArgs $args): void
	{
		Utils::assertProjectLoaded();
		$force = (bool) $args->get('force');
		$label = (string) $args->get('label');

		$replace = (bool) $args->get('replace-latest');

		$mg   = new Migrations();
		$path = $mg->create($force, empty($label) ? null : $label, $replace);

		if ($path) {
			$this->getCli()
				->success($replace ? 'Latest migration written again.' : 'Migration file created.')
				->writeLn($path);
		} else {
			$this->getCli()
				->info($replace ? 'No changes detected: the latest migration was removed.' : 'No changes detected.');
		}
	}

	/**
	 * Checks pending migrations.
	 */
	private function check(KliArgs $args): void
	{
		Utils::assertProjectLoaded();

		$mg  = new Migrations();
		$cli = $this->getCli();

		if ($args->get('json')) {
			$cli->writeJson([
				'state'          => \strtolower(Migrations::getState()->name),
				'db_version'     => Migrations::getCurrentDbVersion(true),
				'source_version' => Migrations::getSourceCodeDbVersion(),
				'pending'        => \array_map(static fn (MigrationInterface $migration) => [
					'label'   => $migration->getLabel(),
					'version' => $migration->getVersion(),
					'date'    => $migration->getTimestamp(),
				], $mg->getPendingMigrations(true)),
			]);
		}

		if ($mg->hasPendingMigrations()) {
			$cli->info('There are pending migrations.');

			$table = $cli->table();
			$table->addHeader('Label', 'label');
			$table->addHeader('Version', 'version');
			$table->addHeader('Date', 'date')
				->setCellFormatter(KliTableFormatter::date('jS F Y, g:i:s a'));

			$table->addRows(\array_map(static fn (MigrationInterface $migration) => [
				'label'   => $migration->getLabel(),
				'version' => $migration->getVersion(),
				'date'    => $migration->getTimestamp(),
			], $mg->getPendingMigrations()));

			$cli->writeLn($table->render(), false);
		} else {
			$cli->success('There are no pending migrations.');
		}
	}

	/**
	 * Runs pending migrations.
	 *
	 * @throws KliException
	 */
	private function run(KliArgs $args): void
	{
		Utils::assertDatabaseAccess();

		$skip_backup = (bool) $args->get('skip-backup');
		$cli         = $this->getCli();
		$mg          = new Migrations();
		$migrations  = $mg->getPendingMigrations(true);

		if (empty($migrations)) {
			$this->getCli()
				->info('There are no pending migrations.');

			return;
		}

		// backup db before running migrations
		if (!$skip_backup) {
			DbCmd::ensureDBBackup($this->getCli());
		}

		$current_db_version = $mg::getCurrentDbVersion(true);

		// we have many migrations but the database seems to be empty
		if (Migrations::DB_NOT_INSTALLED_VERSION === $current_db_version) {
			// we just install the latest migration
			$latest = $mg->getLatestMigration();

			if (null === $latest) {
				// Unreachable through run(), which returns early when nothing is pending, but the
				// guarantee is two screens away: a missing migration is worth one line here rather
				// than a fatal on the next call.
				$cli->error('There is no migration to install. Run "oz migrations create" first.');

				return;
			}

			$cli->info('Database seems empty will try to install the latest migration.');
			$queries_str = '';

			$cli->info(\sprintf(
				'Running migration "%s" generated on "%s" ...',
				$latest->getLabel(),
				\date('jS F Y, g:i:s a', $latest->getTimestamp())
			), false);

			try {
				$mg->install($latest, $queries_str);
			} catch (Throwable $t) {
				$error_data = [];
				if (!empty($queries_str)) {
					$q_file = \sprintf('%s.sql', Random::fileName('debug-db-query'));

					\file_put_contents($q_file, $queries_str);

					$error_data['queries_file'] = $q_file;
				}

				throw new RuntimeException('Latest migration queries execution failed.', $error_data, $t);
			}
		} else {
			foreach ($migrations as $migration) {
				$cli->info(\sprintf(
					'Running migration "%s" generated on "%s" ...',
					$migration->getLabel(),
					\date('jS F Y, g:i:s a', $migration->getTimestamp())
				), false);

				try {
					$mg->updateTo($migration);
				} catch (Throwable $t) {
					$error_message = \sprintf(
						'Migration "%s" generated on "%s" failed.',
						$migration->getLabel(),
						\date('jS F Y, g:i:s a', $migration->getTimestamp())
					);

					throw new RuntimeException($error_message, [
						'label'   => $migration->getLabel(),
						'version' => $migration->getVersion(),
					], $t);
				}
			}
		}
	}

	/**
	 * Rolls back migrations.
	 *
	 * @throws KliException
	 */
	private function rollback(KliArgs $args): void
	{
		Utils::assertDatabaseAccess();

		$mg                 = new Migrations();
		$target_version     = (int) $args->get('to-version');
		$current_db_version = $mg::getCurrentDbVersion(true);

		// make sure target version is less than current version
		if ($target_version >= $current_db_version) {
			$this->getCli()
				->info(\sprintf(
					'Target version "%s" is not less than current version "%s".',
					$target_version,
					$current_db_version
				));

			return;
		}

		// gets all migration between target version and current db version
		$migrations = $mg->getMigrationBetween($target_version, $current_db_version);

		if (empty($migrations)) {
			$this->getCli()
				->info(\sprintf(
					'There are no migrations to rollback from current version "%s" to "%s".',
					$current_db_version,
					$target_version
				));

			return;
		}

		$cli = $this->getCli();

		$cli->info(\sprintf(
			'Rolling back migrations from current version "%s" to "%s" ...',
			$current_db_version,
			$target_version
		));

		// backup db before migrations
		DbCmd::ensureDBBackup($this->getCli());

		$cli->info('This may take a while ...');

		$migrations = \array_reverse($migrations);

		foreach ($migrations as $migration) {
			if ($migration->getVersion() === $target_version) {
				continue;
			}

			$cli->info(\sprintf(
				'%s => %s ...',
				\date('jS F Y, g:i:s a', $migration->getTimestamp()),
				$migration->getLabel(),
			));

			try {
				$mg->rollback($migration);
			} catch (Throwable $e) {
				throw new RuntimeException('Error rolling back migration.', [
					'label'   => $migration->getLabel(),
					'version' => $migration->getVersion(),
				], $e);
			}
		}

		$cli->success('Migrations rolled back successfully.');
	}
}
