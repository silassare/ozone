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

use Kli\KliArgs;
use Kli\Types\KliTypeNumber;
use Override;
use OZONE\Core\Cli\Cli;
use OZONE\Core\Cli\Command;
use OZONE\Core\Cli\Cron\Cron;
use OZONE\Core\Cli\Cron\CronRunner;
use OZONE\Core\Cli\Utils\Utils;
use OZONE\Core\Maintenance\Maintenance;
use Throwable;

/**
 * Class CronCmd.
 */
final class CronCmd extends Command
{
	#[Override]
	protected function describe(): void
	{
		$this->description('Manage cron tasks.');

		if (Utils::isProjectLoaded()) {
			// action: run scheduled cron tasks
			$run = $this->action('run', 'Run the due cron tasks: every minute, from a scheduler (crontab, a timer).');

			$run->handler(function (): void {
				if (!CronRunner::tick(CronRunner::RUNNER_SCHEDULER)) {
					$this->getCli()
						->info('Tick skipped: a maintenance pauses the jobs.');
				}
			});

			// action: the scheduler as a long-running process
			$work = $this->action('work', 'Run the due cron tasks every minute, as a long-running process.');

			$work->option('max-time', 't')
				->description('Stop after this many seconds (0 = run indefinitely).')
				->type(new KliTypeNumber()->min(0)->def(0));

			$work->option('memory', 'e')
				->description('Stop when PHP memory usage exceeds this many MB (0 = unlimited).')
				->type(new KliTypeNumber()->min(0)->def(128));

			$work->handler(self::work(...));

			// action: what runs cron, when it last ran, and its tasks
			$status = $this->action('status', 'Say what runs cron, when it last ran, and its tasks.');

			self::withJsonSupport($status);

			$status->handler(function (): void {
				$cli    = $this->getCli();
				$report = self::report();

				if (Cli::inJsonMode()) {
					$cli->writeJson($report);
				}

				$last = $report['last_tick'];

				$cli->writeLn(\sprintf(
					'Runner:    %s (%s)',
					$report['mode'],
					$report['scheduled'] ? 'scheduled' : 'no scheduler'
				));
				$cli->writeLn(\sprintf(
					'Last tick: %s',
					null !== $report['state_error']
						? 'unknown, its state cannot be read: ' . $report['state_error']
						: (null === $last ? 'never' : \gmdate('Y-m-d H:i:s', $last['at']) . ' UTC, by ' . $last['runner'])
				));

				foreach ($report['tasks'] as $task) {
					$cli->writeLn(\sprintf(
						'  %s  [%s]  %s',
						$task['name'],
						\implode(', ', $task['schedules']),
						$task['description']
					));
				}
			});

			// action: start a specific cron task
			$start = $this->action('start', 'Start a specific cron task.');
			$start->option('name', 'n')
				->description('The name of the task to start.')
				->required()
				->string();

			$start->option('force', 'f')
				->description('Start it even while a maintenance pauses the jobs.')
				->bool()
				->def(false);

			$start->handler(function (KliArgs $args): void {
				$name  = (string) $args->get('name');
				$force = (bool) $args->get('force');

				if (!$force && Maintenance::jobsPaused()) {
					$this->getCli()
						->error(\sprintf(
							'Cron task "%s" not started: jobs are paused by a maintenance. Add --force to'
								. ' start it anyway.',
							$name
						));

					return;
				}

				Cron::start($name, $force);
			});
		}
	}

	/**
	 * What runs cron and when it last ran, as the cron runner records it, and every task with its
	 * schedules and the next time one of them is due.
	 *
	 * @return array{
	 *     mode: string,
	 *     scheduled: bool,
	 *     last_tick: null|array{at: int, runner: string},
	 *     last_scheduler_tick: null|int,
	 *     state_error: null|string,
	 *     tasks: list<array{
	 *         name: string,
	 *         description: string,
	 *         schedules: list<string>,
	 *         next_run_at: null|int,
	 *         in_background: bool,
	 *         one_at_a_time: bool
	 *     }>
	 * }
	 */
	private static function report(): array
	{
		$now   = \time();
		$tasks = [];

		foreach (Cron::getTasks() as $task) {
			$next      = null;
			$schedules = [];

			foreach ($task->getSchedules() as $schedule) {
				$schedules[] = (string) $schedule;

				try {
					$at   = $schedule->getNextRunTime($now);
					$next = null === $next ? $at : \min($next, $at);
				} catch (Throwable) {
					// An expression with no next time: the task has none from this schedule.
				}
			}

			$tasks[] = [
				'name'          => $task->getName(),
				'description'   => $task->getDescription(),
				'schedules'     => $schedules,
				'next_run_at'   => $next,
				'in_background' => $task->shouldRunInBackground(),
				'one_at_a_time' => $task->shouldRunOneAtATime(),
			];
		}

		// The ticks are read from cron's state store, which a database not migrated yet does not
		// have: what is known without it is still said, and the store's error with it, as
		// `oz jobs status` says a queue store's.
		$last_tick      = null;
		$last_scheduler = null;
		$state_error    = null;

		try {
			$last_tick      = CronRunner::lastTick();
			$last_scheduler = CronRunner::lastSchedulerTick();
		} catch (Throwable $t) {
			$state_error = $t->getMessage();
		}

		return [
			'mode'                => CronRunner::mode(),
			'scheduled'           => CronRunner::isScheduled(),
			'last_tick'           => $last_tick,
			'last_scheduler_tick' => $last_scheduler,
			'state_error'         => $state_error,
			'tasks'               => $tasks,
		];
	}

	/**
	 * A tick at the start of every minute, until SIGTERM, SIGINT, `--max-time` or `--memory` stops it.
	 */
	private static function work(KliArgs $args): void
	{
		$max_time   = (int) $args->get('max-time');
		$max_mem_mb = (int) $args->get('memory');
		$started    = \time();
		$stop       = false;

		if (\function_exists('pcntl_signal')) {
			\pcntl_signal(\SIGTERM, static function () use (&$stop): void {
				$stop = true;
			});
			\pcntl_signal(\SIGINT, static function () use (&$stop): void {
				$stop = true;
			});
		}

		while (!$stop) {
			try {
				CronRunner::tick(CronRunner::RUNNER_SCHEDULER);
			} catch (Throwable $t) {
				// One failing tick stops nothing: the next minute is another tick.
				oz_logger()->error($t);
			}

			$next = (\intdiv(\time(), 60) + 1) * 60;

			// A second at a time, so a signal stops it at once.
			while (!$stop && \time() < $next) {
				\sleep(1);

				if (\function_exists('pcntl_signal_dispatch')) {
					\pcntl_signal_dispatch();
				}

				if ($max_time > 0 && (\time() - $started) >= $max_time) {
					$stop = true;
				}
			}

			if ($max_mem_mb > 0 && (\memory_get_usage(true) / 1_048_576) >= $max_mem_mb) {
				$stop = true;
			}
		}
	}
}
