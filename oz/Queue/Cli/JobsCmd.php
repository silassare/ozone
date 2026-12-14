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

namespace OZONE\Core\Queue\Cli;

use Kli\Exceptions\KliException;
use Kli\Exceptions\KliInputException;
use Kli\KliArgs;
use Kli\Types\KliTypeNumber;
use Kli\Types\KliTypeString;
use Override;
use OZONE\Core\Cli\Cli;
use OZONE\Core\Cli\Command;
use OZONE\Core\Cli\Process;
use OZONE\Core\Cli\Server\LocalHost;
use OZONE\Core\Cli\Utils\Utils;
use OZONE\Core\Maintenance\Maintenance;
use OZONE\Core\Queue\JobsManager;
use OZONE\Core\Queue\JobState;
use OZONE\Core\Queue\Queue;
use Throwable;

/**
 * Class JobsCmd.
 */
final class JobsCmd extends Command
{
	/**
	 * @throws KliException
	 */
	#[Override]
	protected function describe(): void
	{
		$this->description('Manage job queue.');

		if (Utils::isProjectLoaded()) {
			$store_type = new KliTypeString();
			$store_type->pattern('~^(' . \implode('|', \array_keys(JobsManager::getStores())) . ')$~');

			$queue_type = new KliTypeString();
			$queue_type->pattern('~^(' . \implode('|', \array_keys(Queue::getQueues())) . ')$~')
				->def(Queue::DEFAULT);

			// how many jobs each queue holds, by state
			$jobs_status = $this->action('status', 'Count the jobs of each queue of each store, by state.');

			self::withJsonSupport($jobs_status);

			$jobs_status->handler(function (): void {
				$cli    = $this->getCli();
				$report = ['paused' => Maintenance::jobsPaused(), 'stores' => self::status()];

				if (Cli::inJsonMode()) {
					$cli->writeJson($report);
				}

				$report['paused'] && $cli->info('A maintenance pauses the jobs.');

				foreach ($report['stores'] as $store) {
					$cli->writeLn(null === $store['error'] ? $store['name'] : $store['name'] . ': ' . $store['error']);

					foreach ($store['queues'] as $queue) {
						$cli->writeLn(\sprintf(
							'  %s: %d pending, %d running (%d stale), %d failed, %d dead-letter',
							$queue['name'],
							$queue['counts']['pending'],
							$queue['counts']['running'],
							$queue['stale'],
							$queue['counts']['failed'],
							$queue['counts']['dead_letter']
						));
					}
				}
			});

			// this is responsible for running jobs added to the queue
			$jobs_run = $this->action('run', 'Run jobs.');

			$jobs_run->option('store', 's')
				->description('The job store to use.')
				->type($store_type);

			$jobs_run->option('queue', 'q')
				->description('The queue name.')
				->type($queue_type);

			$jobs_run->option('worker', 'w')
				->description('The worker name.')
				->string();

			$jobs_run->option('priority', 'p')
				->description('The priority.')
				->number();

			$jobs_run->option('max-jobs', 'm')
				->description('The maximum number of jobs to run.')
				->number();

			$jobs_run->option('job', 'j')
				->description('Run a specific job by ref.')
				->string();

			$jobs_run->option('force', 'f')
				->description('Run the job even if it is locked (also used for async hand-off).')
				->bool();

			$jobs_run->option('despite-maintenance')
				->description('Run the job given with --job even while a maintenance pauses the jobs.')
				->bool();

			// Internal: what a run passes to the process it hands an asynchronous job to.
			$jobs_run->option('handoff')
				->description('The job was handed off by a run that locked it (internal).')
				->bool();

			$jobs_run->handler($this->run(...));

			$jobs_finish = $this->action('finish', 'Finish jobs.');

			$jobs_finish->option('store', 's')
				->description('The job store were the job is.')
				->required()
				->type($store_type);

			$jobs_finish->option('ref', 'r')
				->description('The job ref.')
				->required()
				->string();

			$jobs_finish->handler(self::finish(...));

			// prune
			$jobs_prune = $this->action('prune', 'Delete old terminal-state jobs.');

			$jobs_prune->option('store', 's')
				->description('Restrict pruning to this store. Defaults to all stores.')
				->type($store_type);

			$jobs_prune->option('queue', 'q')
				->description('Restrict pruning to this queue.')
				->type($queue_type);

			$jobs_prune->option('state', 't')
				->description('Restrict pruning to jobs in this state (done|failed|dead_letter|cancelled).')
				->string();

			$jobs_prune->option('older-than', 'o')
				->description('Only delete jobs older than this many seconds (default: 86400 = 24 h).')
				->type(new KliTypeNumber()->min(0)->def(86400));

			$jobs_prune->handler(self::prune(...));

			// dead-letter
			$jobs_dl = $this->action('dead-letter', 'Manage dead-letter jobs.');

			$jobs_dl->option('store', 's')
				->description('Restrict to this store.')
				->type($store_type);

			$jobs_dl->option('queue', 'q')
				->description('Restrict to this queue.')
				->type($queue_type);

			$jobs_dl->option('action', 'a')
				->description('What to do: list, retry, delete.')
				->string()
				->def('list');

			$jobs_dl->handler(self::deadLetter(...));

			//  cancel
			$jobs_cancel = $this->action('cancel', 'Cancel a pending job.');

			$jobs_cancel->option('store', 's')
				->description('The job store.')
				->required()
				->type($store_type);

			$jobs_cancel->option('ref', 'r')
				->description('The job ref.')
				->required()
				->string();

			$jobs_cancel->handler(self::cancel(...));

			// work (daemon)
			$jobs_work = $this->action('work', 'Run a persistent queue worker daemon.');

			$jobs_work->option('store', 's')
				->description('Restrict to this job store.')
				->type($store_type);

			$jobs_work->option('queue', 'q')
				->description('The queue to process.')
				->type($queue_type);

			$jobs_work->option('worker', 'w')
				->description('Only process this worker class.')
				->string();

			$jobs_work->option('sleep', 'l')
				->description('Seconds to sleep between polls when the queue is empty.')
				->type(new KliTypeNumber()->min(0)->def(3));

			$jobs_work->option('max-time', 't')
				->description('Stop after this many seconds (0 = run indefinitely).')
				->type(new KliTypeNumber()->min(0)->def(0));

			$jobs_work->option('max-jobs', 'm')
				->description('Stop after processing this many jobs (0 = unlimited).')
				->type(new KliTypeNumber()->min(0)->def(0));

			$jobs_work->option('memory', 'e')
				->description('Stop when PHP memory usage exceeds this many MB (0 = unlimited).')
				->type(new KliTypeNumber()->min(0)->def(128));

			$jobs_work->handler(self::work(...));

			// supervisor
			$jobs_supervisor = $this->action('supervisor', 'Generate a supervisord config for the queue worker.');

			$jobs_supervisor->option('queue', 'q')
				->description('The queue to process.')
				->type($queue_type);

			$jobs_supervisor->option('workers', 'n')
				->description('Number of worker processes (numprocs).')
				->type(new KliTypeNumber()->min(1)->def(1));

			$jobs_supervisor->option('sleep', 'l')
				->description('Seconds to sleep between polls when the queue is empty.')
				->type(new KliTypeNumber()->min(0)->def(3));

			$jobs_supervisor->option('memory', 'e')
				->description('Memory limit in MB per worker process.')
				->type(new KliTypeNumber()->min(0)->def(128));

			$jobs_supervisor->option('log-dir', 'd')
				->description('Directory for worker log files.')
				->type(new KliTypeString()->def('/var/log/ozone'));

			$jobs_supervisor->option('user', 'u')
				->description('OS user to run the workers as.')
				->string();

			$jobs_supervisor->option('php')
				->description(
					'The absolute path of the PHP command line the workers run with; this machine\'s by'
						. ' default (OZ_PHP_CLI_BINARY, or the one running `oz`).'
				)
				->string();

			$jobs_supervisor->option('output', 'o')
				->description('Write the generated config to this file path instead of stdout.')
				->string();

			$jobs_supervisor->handler(self::supervisor(...));
		}
	}

	/**
	 * Every store, and in each the jobs of every queue this project knows -- its own and cron's -- by
	 * state, with the running ones whose lock has expired (stale). A store that cannot be read is
	 * reported with its error, and the others still are.
	 *
	 * @return list<array{
	 *     name: string,
	 *     error: null|string,
	 *     queues: list<array{name: string, counts: array<string, int>, stale: int}>
	 * }>
	 */
	private static function status(): array
	{
		$names = \array_values(\array_unique([
			Queue::DEFAULT,
			Queue::CRON_SYNC,
			Queue::CRON_ASYNC,
			...\array_map('strval', \array_keys(Queue::getQueues())),
		]));
		$stores = [];

		foreach (JobsManager::getStores() as $store) {
			$queues = [];
			$error  = null;

			try {
				foreach ($names as $name) {
					$counts = [];

					foreach (JobState::cases() as $state) {
						$counts[\strtolower($state->name)] = $store->count($name, $state);
					}

					$queues[] = ['name' => $name, 'counts' => $counts, 'stale' => \count($store->listStale($name))];
				}
			} catch (Throwable $t) {
				$queues = [];
				$error  = $t->getMessage();
			}

			$stores[] = ['name' => $store->getName(), 'error' => $error, 'queues' => $queues];
		}

		return $stores;
	}

	private static function finish(KliArgs $args): void
	{
		$store = (string) $args->get('store');
		$ref   = (string) $args->get('ref');

		JobsManager::finish(JobsManager::getStore($store)
			->getOrFail($ref));
	}

	private static function prune(KliArgs $args): void
	{
		$store_name  = $args->get('store');
		$queue_name  = $args->get('queue');
		$state_raw   = $args->get('state');
		$older_than  = (int) $args->get('older-than');

		$state = null;

		if (null !== $state_raw) {
			$state = match ($state_raw) {
				'done'        => JobState::DONE,
				'failed'      => JobState::FAILED,
				'dead_letter' => JobState::DEAD_LETTER,
				'cancelled'   => JobState::CANCELLED,
				default       => throw new KliInputException(
					\sprintf('Unknown state "%s". Use: done, failed, dead_letter, cancelled.', $state_raw)
				),
			};
		}

		$total = 0;

		foreach (JobsManager::getStores() as $store) {
			if (null !== $store_name && $store->getName() !== $store_name) {
				continue;
			}

			$total += $store->prune($older_than, $state, $queue_name);
		}

		echo \sprintf("Pruned %d job(s).\n", $total);
	}

	private static function deadLetter(KliArgs $args): void
	{
		$store_name = $args->get('store');
		$queue_name = $args->get('queue');
		$action     = (string) ($args->get('action') ?? 'list');

		$count = 0;

		foreach (JobsManager::getStores() as $store) {
			if (null !== $store_name && $store->getName() !== $store_name) {
				continue;
			}

			$jobs = $store->list($queue_name, null, JobState::DEAD_LETTER);

			foreach ($jobs as $job) {
				++$count;

				if ('list' === $action) {
					echo \sprintf(
						"[%s] %s worker=%s queue=%s tries=%d/%d\n",
						$job->getRef(),
						$job->getName(),
						$job->getWorker(),
						$job->getQueue(),
						$job->getTryCount(),
						$job->getRetryMax()
					);

					continue;
				}

				if ('retry' === $action) {
					$job->setState(JobState::PENDING)
						->setRunAfter(null)
						->setTryCount(0);
					$store->update($job);

					continue;
				}

				if ('delete' === $action) {
					$store->delete($job);

					continue;
				}

				throw new KliInputException(
					\sprintf('Unknown action "%s". Use: list, retry, delete.', $action)
				);
			}
		}

		if ('list' !== $action) {
			echo \sprintf("Dead-letter %s: %d job(s) affected.\n", $action, $count);
		} elseif (0 === $count) {
			echo "No dead-letter jobs found.\n";
		}
	}

	private function run(KliArgs $args): void
	{
		$store   = $args->get('store');
		$job_ref = $args->get('job');
		$force   = (bool) $args->get('force');

		if (null !== $job_ref) {
			if (null === $store) {
				// Not the option's own required(): without --job this action runs the queue of every
				// registered store, which is what leaving it out means there.
				throw new KliInputException(
					\sprintf('Running the single job "%s" needs the store holding it: --store.', $job_ref)
				);
			}

			$job = JobsManager::getStore((string) $store)->getOrFail($job_ref);

			if ($args->get('handoff')) {
				if (!JobsManager::runHandedOff($job)) {
					$this->getCli()
						->info(\sprintf('Job "%s" given back, pending: a maintenance pauses the jobs.', $job_ref));
				}

				return;
			}

			$despite = (bool) $args->get('despite-maintenance');

			if (!$despite && Maintenance::jobsPaused()) {
				$this->getCli()
					->error(\sprintf(
						'Job "%s" not run: jobs are paused by a maintenance. Add --despite-maintenance to'
							. ' run it anyway.',
						$job_ref
					));

				return;
			}

			if ($force) {
				if ($job->isLocked()) {
					// Job is already locked (forced takeover): skip lock acquisition and run directly.
					JobsManager::forceRunJob($job, $despite);
				} else {
					// Not locked yet: acquire lock normally then run.
					JobsManager::runJob($job, $despite);
				}
			} else {
				// Normal single-job mode: fail if locked.
				if (!JobsManager::runJob($job, $despite)) {
					throw new KliInputException(
						\sprintf('Job "%s" is locked. Use --force to run it anyway.', $job_ref)
					);
				}
			}

			return;
		}

		$worker   = $args->get('worker');
		$queue    = (string) $args->get('queue');
		$priority = $args->get('priority');
		$max_jobs = $args->get('max-jobs');

		if (Maintenance::jobsPaused()) {
			$this->getCli()
				->info('No job run: a maintenance pauses the jobs.');

			return;
		}

		JobsManager::run($store, $queue, $worker, $priority, $max_jobs);
	}

	private static function cancel(KliArgs $args): void
	{
		$store_name = (string) $args->get('store');
		$ref        = (string) $args->get('ref');

		$job = JobsManager::getStore($store_name)->getOrFail($ref);

		if ($job->cancel()) {
			echo \sprintf("Job %s cancelled.\n", $ref);
		} else {
			echo \sprintf(
				"Job %s could not be cancelled (state: %s, locked: %s).\n",
				$ref,
				$job->getState()->name,
				$job->isLocked() ? 'yes' : 'no'
			);
		}
	}

	private static function work(KliArgs $args): void
	{
		$store_name  = $args->get('store');
		$queue_name  = (string) ($args->get('queue') ?? Queue::DEFAULT);
		$worker_name = $args->get('worker');
		$sleep       = (int) ($args->get('sleep') ?? 3);
		$max_time    = (int) ($args->get('max-time') ?? 0);
		$max_jobs    = (int) ($args->get('max-jobs') ?? 0);
		$max_mem_mb  = (int) ($args->get('memory') ?? 128);

		$started  = \time();
		$jobs_run = 0;
		$stop     = false;

		// Install SIGTERM / SIGINT handlers for graceful shutdown.
		if (\function_exists('pcntl_signal')) {
			\pcntl_signal(\SIGTERM, static function () use (&$stop): void {
				$stop = true;
			});
			\pcntl_signal(\SIGINT, static function () use (&$stop): void {
				$stop = true;
			});
		}

		while (!$stop) {
			if (\function_exists('pcntl_signal_dispatch')) {
				\pcntl_signal_dispatch();
			}

			// Time limit: stop after max_time seconds.
			if ($max_time > 0 && (\time() - $started) >= $max_time) {
				break;
			}

			// Memory limit: stop when PHP heap exceeds max_mem_mb MB.
			if ($max_mem_mb > 0 && (\memory_get_usage(true) / 1_048_576) >= $max_mem_mb) {
				break;
			}

			$remaining = $max_jobs > 0 ? ($max_jobs - $jobs_run) : null;
			$ran       = JobsManager::run($store_name, $queue_name, $worker_name, null, $remaining);
			$jobs_run += $ran;

			// Job count limit reached.
			if ($max_jobs > 0 && $jobs_run >= $max_jobs) {
				break;
			}

			// Back off only when the queue was empty to avoid tight busy-loops.
			if (0 === $ran) {
				\sleep($sleep);
			}
		}
	}

	private static function supervisor(KliArgs $args): void
	{
		$queue       = (string) ($args->get('queue') ?? Queue::DEFAULT);
		$workers     = (int) ($args->get('workers') ?? 1);
		$sleep       = (int) ($args->get('sleep') ?? 3);
		$memory      = (int) ($args->get('memory') ?? 128);
		$log_dir     = \rtrim(
			(string) ($args->get('log-dir') ?? scope()->getLogsDir()->cd('supervisor', true)->getRoot()),
			'/'
		);
		$user        = (string) ($args->get('user') ?? '');
		$output_file = $args->get('output');

		// Use the ozone package binary (same resolution as workAsync).
		$bin = \dirname(OZ_OZONE_DIR) . \DIRECTORY_SEPARATOR . 'bin' . \DIRECTORY_SEPARATOR . 'oz';

		$program_name = 'ozone-worker-' . $queue;
		// The PHP that supervisord starts the workers with: named, not left to supervisord's PATH,
		// where a plain `php` may be another version's or no PHP at all.
		$php          = Process::hostPhpBinary(new LocalHost(), (string) ($args->get('php') ?? ''));
		$command      = \sprintf(
			'%s %s jobs work --queue=%s --memory=%d --sleep=%d',
			$php,
			$bin,
			$queue,
			$memory,
			$sleep
		);
		$log_file     = $log_dir . '/worker-' . $queue . '.log';

		$lines   = [];
		$lines[] = "[program:{$program_name}]";
		$lines[] = 'process_name=%(program_name)s_%(process_num)02d';
		$lines[] = "command={$command}";
		$lines[] = 'autostart=true';
		$lines[] = 'autorestart=true';
		$lines[] = 'stopasexpected=true';
		$lines[] = "numprocs={$workers}";
		$lines[] = 'redirect_stderr=true';
		$lines[] = "stdout_logfile={$log_file}";
		$lines[] = 'stopwaitsecs=3600';

		if ('' !== $user) {
			$lines[] = "user={$user}";
		}

		$conf = \implode("\n", $lines) . "\n";

		if (null !== $output_file) {
			\file_put_contents($output_file, $conf);
			echo \sprintf("Supervisor config written to: %s\n", $output_file);
		} else {
			echo $conf;
		}
	}
}
