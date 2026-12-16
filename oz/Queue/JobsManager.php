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

namespace OZONE\Core\Queue;

use OZONE\Core\App\Keys;
use OZONE\Core\Cli\Process;
use OZONE\Core\Exceptions\BaseException;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Maintenance\Maintenance;
use OZONE\Core\Queue\Hooks\JobBeforeStart;
use OZONE\Core\Queue\Hooks\JobCancelled;
use OZONE\Core\Queue\Hooks\JobFinished;
use OZONE\Core\Queue\Interfaces\JobContractInterface;
use OZONE\Core\Queue\Interfaces\JobStoreInterface;
use OZONE\Core\Queue\Interfaces\WorkerInterface;
use OZONE\Core\Utils\JSONResult;
use Throwable;

/**
 * Class JobsManager.
 *
 * Static execution engine for the job queue.
 *
 * Maintains two global registries: worker classes (keyed by worker name) and job stores
 * (keyed by store name). {@link run()} iterates PENDING jobs from one or more stores,
 * resolves the correct worker via {@link WorkerInterface::fromPayload()}, calls
 * {@link WorkerInterface::work()}, then persists the result, error, and final state on
 * the {@link JobContractInterface}.
 *
 * Fires {@link JobBeforeStart} before a job begins and {@link JobFinished} after a job
 * completes successfully.
 */
final class JobsManager
{
	/**
	 * @var JobStoreInterface[]
	 */
	private static array $stores = [];

	/** @var array<string, class-string<WorkerInterface>> */
	private static array $workers = [];

	/**
	 * Register a worker.
	 *
	 * @param class-string<WorkerInterface> $worker_class
	 */
	public static function registerWorker(string $worker_class): void
	{
		if (!\is_subclass_of($worker_class, WorkerInterface::class)) {
			throw new RuntimeException(\sprintf(
				'Worker "%s" must implement %s',
				$worker_class,
				WorkerInterface::class
			));
		}

		$worker_name = $worker_class::getName();

		if (isset(self::$workers[$worker_name])) {
			throw new RuntimeException('Worker already registered: ' . $worker_name);
		}

		self::$workers[$worker_name] = $worker_class;
	}

	/**
	 * Gets all registered workers.
	 *
	 * @return array<string, class-string<WorkerInterface>>
	 */
	public static function getWorkers(): array
	{
		return self::$workers;
	}

	/**
	 * Gets a worker.
	 *
	 * @return class-string<WorkerInterface>
	 */
	public static function getWorker(string $worker_name): string
	{
		if (!isset(self::$workers[$worker_name])) {
			throw new RuntimeException('Worker not registered: ' . $worker_name);
		}

		return self::$workers[$worker_name];
	}

	/**
	 * Register a job store.
	 */
	public static function registerStore(JobStoreInterface $store): void
	{
		if (isset(self::$stores[$store->getName()])) {
			throw new \RuntimeException('Job store already registered: ' . $store->getName());
		}

		self::$stores[$store->getName()] = $store;
	}

	/**
	 * Gets all registered job stores.
	 *
	 * @return array<string, JobStoreInterface>
	 */
	public static function getStores(): array
	{
		return self::$stores;
	}

	/**
	 * Get a job store.
	 */
	public static function getStore(string $store_name): JobStoreInterface
	{
		if (!isset(self::$stores[$store_name])) {
			throw new \RuntimeException('Job store not registered: ' . $store_name);
		}

		return self::$stores[$store_name];
	}

	/**
	 * Run jobs in a queue.
	 *
	 * The work is taken one job at a time, most urgent first
	 * ({@see JobStoreInterface::claimable()}), and a pass runs no more jobs than were waiting when
	 * it began.
	 *
	 * While a maintenance pauses the jobs ({@see Maintenance::jobsPaused()}), a pass runs none and
	 * leaves them pending, and one under way stops before its next job: the jobs wait for
	 * `oz maintenance off`, they are neither failed nor dropped.
	 *
	 * @param null|string $store_name  the store name, if null all registered store will be
	 *                                 used
	 * @param string      $queue_name  The queue name
	 * @param null|string $worker_name the worker name, if null all workers will be used
	 * @param null|int    $priority    the job priority, if null job will be run regardless of
	 *                                 its priority
	 * @param null|int    $max_job     the max number of jobs to run, if null all jobs will be
	 *                                 run
	 *
	 * @return int the number of jobs this pass ran
	 */
	public static function run(
		?string $store_name = null,
		string $queue_name = Queue::DEFAULT,
		?string $worker_name = null,
		?int $priority = null,
		?int $max_job = null
	): int {
		if (Maintenance::jobsPaused()) {
			return 0;
		}

		$queue                  = Queue::get($queue_name);
		$max_consecutive_errors = $queue->getMaxConsecutiveErrorsCount();
		$max_errors_count       = $queue->getMaxErrorsCount();

		$errors_count             = 0;
		$consecutive_errors_count = 0;
		$jobs_count               = 0;

		foreach (self::$stores as $store) {
			if (null !== $store_name && $store->getName() !== $store_name) {
				continue;
			}

			self::reclaimStale($store, $queue->getName());

			foreach ($store->claimable($queue->getName(), $worker_name, $priority) as $job) {
				if (!self::runJob($job)) {
					// Paused since the pass began: what is left waits for the end of the maintenance.
					if (Maintenance::jobsPaused()) {
						break 2;
					}

					// Another worker locked it between the store answering and the lock being taken.
					// Not an error, and not this worker's job: the next ask skips it.
					continue;
				}

				if (JobState::FAILED === $job->getState()) {
					if ($queue->shouldStopOnError()) {
						throw new RuntimeException(\sprintf(
							'Job "%s" failed in queue "%s".',
							$job->getRef(),
							$queue->getName()
						));
					}
					++$errors_count;
					++$consecutive_errors_count;
				} elseif (JobState::DONE === $job->getState()) {
					$consecutive_errors_count = 0;
				}

				if ($errors_count >= $max_errors_count || $consecutive_errors_count >= $max_consecutive_errors) {
					throw new RuntimeException(\sprintf(
						'Queue "%s" has reached the maximum number of errors allowed.',
						$queue->getName()
					));
				}

				// Counted whether or not a maximum was asked for: this is the number the function
				// answers, and inside the test for a maximum it counted nothing in the common call.
				++$jobs_count;

				if (null !== $max_job && $jobs_count >= $max_job) {
					break 2;
				}
			}
		}

		return $jobs_count;
	}

	/**
	 * Cancel a pending, unlocked job.
	 *
	 * Sets the job state to CANCELLED and dispatches {@link JobCancelled}.
	 * Returns false when the job cannot be cancelled: it is already running,
	 * in a terminal state, or held by another worker (locked).
	 */
	public static function cancel(JobContractInterface $job_contract): bool
	{
		if (JobState::PENDING !== $job_contract->getState()) {
			return false;
		}

		if ($job_contract->isLocked()) {
			return false;
		}

		$job_contract->setState(JobState::CANCELLED);
		$job_contract->save();

		new JobCancelled($job_contract)->dispatch();

		$batch_id = $job_contract->getBatchId();

		if (null !== $batch_id) {
			BatchManager::onJobSettled($job_contract, $batch_id);
		}

		return true;
	}

	/**
	 * Settles the jobs of a queue that a dead process left behind, and says how many.
	 *
	 * A job whose worker ended without finishing it stays RUNNING with its lock held; its store
	 * says which of those outlived their lock lease ({@see JobStoreInterface::listStale()}). Each
	 * is settled as the failed attempt it is, through {@see self::finish()}: the attempt is
	 * counted, the job waits out its retry delay while it has tries left, and it is dead-lettered
	 * once it does not.
	 *
	 * Handing it straight back as PENDING instead -- which is what a bulk reset does -- consults
	 * neither `retry_max` nor `retry_delay`: the job is picked up again at once, for ever, and the
	 * cap it carries never caps.
	 */
	public static function reclaimStale(JobStoreInterface $store, string $queue_name): int
	{
		$count = 0;

		foreach ($store->listStale($queue_name) as $job) {
			$job->incrementTryCount();
			$job->setState(JobState::FAILED);
			$job->setResult(
				$job->getResult()
					->setError('The job was abandoned: the process working on it ended without finishing it.')
			);

			self::finish($job);

			++$count;
		}

		return $count;
	}

	/**
	 * Run a job.
	 *
	 * Returns false, the job left pending and unlocked, when another worker holds it or while a
	 * maintenance pauses the jobs ({@see Maintenance::jobsPaused()}), unless told to run it despite
	 * the maintenance: an operator's explicit choice, never a runner's.
	 */
	public static function runJob(JobContractInterface $job_contract, bool $despite_maintenance = false): bool
	{
		if (!$despite_maintenance && Maintenance::jobsPaused()) {
			return false;
		}

		if ($job_contract->lock()) {
			new JobBeforeStart($job_contract)->dispatch();

			$job_contract->setState(JobState::RUNNING);
			$job_contract->save();

			try {
				$worker_class = self::getWorker($job_contract->getWorker());
				$worker       = $worker_class::fromPayload($job_contract->getPayload());

				// Decide whether to spawn a subprocess or run synchronously.
				// For async workers, degrade to synchronous execution when the queue's
				// concurrent limit is reached (counts RUNNING jobs, including this one).
				$run_async = $worker->isAsync();

				if ($run_async) {
					$queue          = Queue::get($job_contract->getQueue());
					$max_concurrent = $queue->getMaxConcurrent();

					if (null !== $max_concurrent) {
						$running = $job_contract->getStore()->count(
							$job_contract->getQueue(),
							JobState::RUNNING
						);

						if ($running > $max_concurrent) {
							$run_async = false;
						}
					}
				}

				if ($run_async) {
					// Keep the lock held. The subprocess receives the ref via --job, --force and
					// --handoff, and owns the job until finish() releases the lock.
					self::workAsync($job_contract);
				} else {
					// Count the attempt and record when work actually begins.
					$job_contract->incrementTryCount();
					$job_contract->setStartedAt((float) \microtime(true));
					$job_contract->save();

					$worker->work($job_contract);
					$result = $worker->getResult();
					$job_contract->setResult($result);

					if ($result->isError()) {
						$job_contract->setState(JobState::FAILED);
					} else {
						$job_contract->setState(JobState::DONE);
					}

					self::finish($job_contract);
				}
			} catch (Throwable $t) {
				$job_contract->setState(JobState::FAILED);

				$result = isset($worker) ? $worker->getResult() : new JSONResult();

				$result->setError($t->getMessage())
					->setData(BaseException::throwableDescribe($t, true));

				$job_contract->setResult($result);
				self::finish($job_contract);
			}

			return true;
		}

		return false;
	}

	/**
	 * Finish a job.
	 *
	 * On failure with remaining retries, sets `run_after` to enforce the retry delay then
	 * resets state to PENDING. When all retries are exhausted, transitions to DEAD_LETTER.
	 * On success, dispatches the next job in the chain (if any) and notifies BatchManager.
	 */
	public static function finish(
		JobContractInterface $job_contract
	): void {
		$job_contract->setEndedAt((float) \microtime(true));

		if (JobState::FAILED === $job_contract->getState()) {
			if ($job_contract->getTryCount() < $job_contract->getRetryMax()) {
				// Enforce retry delay: job will not be picked up until run_after elapses.
				$delay = $job_contract->getRetryDelay();
				$job_contract->setRunAfter(\time() + $delay);
				$job_contract->setState(JobState::PENDING);
			} else {
				// All retries exhausted -- move to dead-letter queue.
				$job_contract->setState(JobState::DEAD_LETTER);
			}
		}

		$job_contract->save();
		$job_contract->unlock();

		$final_state = $job_contract->getState();

		if (JobState::DONE === $final_state) {
			new JobFinished($job_contract)->dispatch();

			// Dispatch next job in chain (if any).
			$chain = $job_contract->getChain();

			if (!empty($chain)) {
				$next      = \array_shift($chain);
				$worker    = $next['worker'] ?? null;
				$payload   = $next['payload'] ?? [];
				$queue     = $next['queue'] ?? $job_contract->getQueue();
				$remaining = $chain; // jobs after the one we just shifted

				if (null !== $worker && isset(self::$workers[$worker])) {
					$ref      = Keys::id64();
					$next_job = new Job($ref, $worker, (array) $payload)
						->setQueue((string) $queue)
						->setName($worker)
						->setChain($remaining)
						->setBatchId($job_contract->getBatchId())
						->setMember($job_contract->getMember());

					$job_contract->getStore()->add($next_job);
				}
			}
		}

		// Notify batch manager when the job has settled into a terminal state.
		$terminal_states = [JobState::DONE, JobState::FAILED, JobState::DEAD_LETTER, JobState::CANCELLED];

		if (\in_array($final_state, $terminal_states, true)) {
			$batch_id = $job_contract->getBatchId();

			if (null !== $batch_id) {
				BatchManager::onJobSettled($job_contract, $batch_id);
			}
		}
	}

	/**
	 * Runs a job a run handed off to a process of its own ({@see self::workAsync()}).
	 *
	 * While a maintenance pauses the jobs, gives the job back instead: pending and unlocked, its try
	 * not counted, as a paused {@see self::runJob()} leaves a job it did not take. The run that
	 * handed it off locked it and set it running before the pause, but its work has not begun, so
	 * nothing is undone by waiting; running it would be work done while the jobs are paused, and
	 * leaving it locked would hold it until it is reclaimed as stale, which spends a try on a job
	 * that never failed.
	 *
	 * @return bool whether it ran
	 */
	public static function runHandedOff(JobContractInterface $job_contract): bool
	{
		if (Maintenance::jobsPaused()) {
			$job_contract->setState(JobState::PENDING);
			$job_contract->save();
			$job_contract->unlock();

			return false;
		}

		self::forceRunJob($job_contract, true);

		return true;
	}

	/**
	 * Continue execution of an async-dispatched job.
	 *
	 * Called by the CLI subprocess after receiving --job and --force. The job is assumed
	 * to be locked and in RUNNING state from the dispatching process. This method
	 * bypasses the lock() check -- the subprocess is the designated handler and is
	 * responsible for the final unlock via finish().
	 *
	 * Refused while a maintenance pauses the jobs, unless told to run it despite the maintenance:
	 * whoever forces a job past its lock has not thereby chosen to run it during a pause. A job
	 * handed off before the pause goes through {@see self::runHandedOff()}, which gives it back.
	 *
	 * @throws RuntimeException while the jobs are paused and $despite_maintenance is false
	 */
	public static function forceRunJob(JobContractInterface $job_contract, bool $despite_maintenance = false): void
	{
		if (!$despite_maintenance && Maintenance::jobsPaused()) {
			throw new RuntimeException(\sprintf(
				'Job "%s" not run: jobs are paused by a maintenance ("oz maintenance off" ends it).',
				$job_contract->getRef()
			));
		}

		// Count the attempt and record when work actually begins.
		$job_contract->incrementTryCount();
		$job_contract->setStartedAt((float) \microtime(true));
		$job_contract->save();

		try {
			$worker_class = self::getWorker($job_contract->getWorker());
			$worker       = $worker_class::fromPayload($job_contract->getPayload());

			$worker->work($job_contract);
			$result = $worker->getResult();
			$job_contract->setResult($result);

			if ($result->isError()) {
				$job_contract->setState(JobState::FAILED);
			} else {
				$job_contract->setState(JobState::DONE);
			}

			self::finish($job_contract);
		} catch (Throwable $t) {
			$job_contract->setState(JobState::FAILED);

			$result = isset($worker) ? $worker->getResult() : new JSONResult();

			$result->setError($t->getMessage())
				->setData(BaseException::throwableDescribe($t, true));

			$job_contract->setResult($result);
			self::finish($job_contract);
		}
	}

	/**
	 * Hand off a locked job to a background subprocess.
	 *
	 * The lock is kept held. The subprocess receives the job ref via --job
	 * and calls runHandedOff(), which owns the job from that point and releases
	 * the lock via finish(). If Process::start() throws, the exception propagates
	 * to runJob()'s catch block, which calls finish() -> unlock() exactly once.
	 */
	private static function workAsync(
		JobContractInterface $job_contract,
	): void {
		// Keep the lock held -- the subprocess takes over via runHandedOff().
		//
		// Use the ozone package bin/oz script (resolved from OZ_OZONE_DIR) rather
		// than OZ_PROJECT_DIR.'bin/oz', because freshly scaffolded projects do not
		// have a project-level bin/ directory; the binary lives inside the package.
		$bin = \dirname(OZ_OZONE_DIR) . \DIRECTORY_SEPARATOR . 'bin' . \DIRECTORY_SEPARATOR . 'oz';
		// Process::php(): a request runs this when its cron tick runs a queue, so neither its binary
		// (php-fpm, php-cgi, a server's) nor its environment (the request's own, under CGI) is the
		// job's.
		$cmd = [
			$bin,
			'jobs',
			'run',
			'--store=' . $job_contract->getStore()->getName(),
			'--job=' . $job_contract->getRef(),
			'--force',
			'--handoff',
		];

		// Two measures are required to truly detach the subprocess on Linux:
		//
		// 1. 'create_new_console' — prevents Process::__destruct() from calling
		//    stop() (which sends SIGTERM then SIGKILL) when this temporary Process
		//    object goes out of scope at the end of workAsync().
		//
		// 2. disableOutput() — routes subprocess stdout/stderr to /dev/null instead
		//    of anonymous pipes. Without this, __destruct() closes the read-end of
		//    those pipes and the subprocess gets SIGPIPE on its next write, killing
		//    it even though stop() was never called.
		$process = Process::php($cmd, OZ_PROJECT_DIR);
		$process->setOptions(['create_new_console' => true]);
		$process->disableOutput();
		$process->start();
	}
}
