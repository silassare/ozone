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

use Gobl\CRUD\Exceptions\CRUDException;
use Gobl\Exceptions\GoblException;
use Gobl\ORM\Exceptions\ORMException;
use InvalidArgumentException;
use OZONE\Core\App\Keys;
use OZONE\Core\Db\OZJobBatch;
use OZONE\Core\Db\OZJobBatchesQuery;
use OZONE\Core\Queue\Hooks\BatchFinished;
use OZONE\Core\Queue\Interfaces\BatchDispatcherInterface;
use OZONE\Core\Queue\Interfaces\JobContractInterface;
use OZONE\Core\Queue\Interfaces\JobInterface;
use OZONE\Core\Queue\Interfaces\JobStoreInterface;
use OZONE\Core\Queue\Interfaces\WorkerInterface;

/**
 * Class BatchManager.
 *
 * Creates and monitors job batches. A batch is a list of members, one per worker given: each
 * member's work is the job it starts with and every job that job leads to -- its chained jobs and
 * the follow-up jobs it adds ({@see self::follow()}), a wait or a retry scheduled later included.
 * A member is settled when all of those are in a terminal state; when every member is,
 * {@link BatchFinished} is dispatched, once.
 *
 * A batch with a concurrency runs at most that many members at once: the first ones start when it
 * is created, and each time a member settles the next one starts. Without one, every member starts
 * at once, as it always did.
 *
 * The jobs are written by a dispatcher ({@see BatchDispatcherInterface}): the store at once by
 * default, or one of the caller's, which can write them in its own transaction.
 *
 * ### Creating a batch
 *
 * ```php
 * $batch = BatchManager::create([
 *     'img-1' => new ProcessImageWorker('img-1'),
 *     'img-2' => new ProcessImageWorker('img-2'),
 * ], Queue::DEFAULT, 'resize-images', concurrency: 5);
 * ```
 *
 * ### A member's work spanning several jobs
 *
 * ```php
 * // In a worker's work(): one more job for the same member, in ten minutes.
 * BatchManager::follow($job_contract, new PollWorker($id), \time() + 600);
 * ```
 *
 * ### Listening for completion
 *
 * ```php
 * BatchFinished::listen(function (BatchFinished $e) {
 *     oz_logger()->info('Batch finished', ['id' => $e->batch_id, 'error' => $e->has_error]);
 * });
 * ```
 */
final class BatchManager
{
	/**
	 * Terminal states -- a job in one of these states is considered settled.
	 */
	public const array TERMINAL_STATES = [
		JobState::DONE,
		JobState::FAILED,
		JobState::DEAD_LETTER,
		JobState::CANCELLED,
	];

	/**
	 * How long, in seconds, one process may hold the right to start a batch's next members before
	 * another takes it over: a process that died holding it does not stop the batch.
	 */
	public const int START_LEASE = 60;

	/**
	 * How many times a process looks again for members to start, when members settled while it
	 * was starting others. Each look starts every member there is room for, so this is never
	 * reached by a batch that is not being settled faster than it can start members.
	 */
	public const int START_ROUNDS_MAX = 64;

	/**
	 * How deep batches may nest: a batch held by a member of a batch held by a member... A depth no
	 * honest caller reaches, so a member that keeps nesting itself is stopped with an error instead
	 * of filling the queue.
	 */
	public const int NESTING_DEPTH_MAX = 16;

	/**
	 * Create a batch and start its members.
	 *
	 * Each worker is a member, keyed by its key in `$workers` (its position in a list). Without a
	 * concurrency every member's job is written at once; with one, the first `$concurrency` are,
	 * and the others are kept on the batch, in order, until there is room. A batch with no worker
	 * is finished at once.
	 *
	 * @param array<array-key, WorkerInterface>               $workers     the members' workers
	 * @param string                                          $queue_name  the queue of their jobs
	 * @param null|string                                     $name        a human-readable name
	 * @param string                                          $store_name  the store of their jobs
	 * @param null|int                                        $concurrency at most this many members
	 *                                                                     running at once (>= 1)
	 * @param null|string                                     $dispatcher  the class implementing
	 *                                                                     {@see BatchDispatcherInterface}
	 *                                                                     that writes the jobs; the
	 *                                                                     store at once when null
	 *
	 * @return OZJobBatch the persisted batch entity
	 *
	 * @param null|string                                     $parent_batch_id the batch whose member
	 *                                                                         holds this one: that
	 *                                                                         member settles only once
	 *                                                                         this batch has finished
	 * @param null|string                                     $parent_member   that member's key
	 *
	 * @throws CRUDException
	 * @throws GoblException
	 * @throws ORMException
	 * @throws InvalidArgumentException when the concurrency or the dispatcher is not one, the parent
	 *                                  is half given, unknown or finished, or nested too deep
	 */
	public static function create(
		array $workers,
		string $queue_name = Queue::DEFAULT,
		?string $name = null,
		string $store_name = Queue::DEFAULT_STORE,
		?int $concurrency = null,
		?string $dispatcher = null,
		?string $parent_batch_id = null,
		?string $parent_member = null,
	): OZJobBatch {
		if (null !== $concurrency && $concurrency < 1) {
			throw new InvalidArgumentException(\sprintf('A batch runs at least one member at once, not %d.', $concurrency));
		}

		if (null !== $dispatcher) {
			self::assertDispatcher($dispatcher);
		}

		$depth = 0;

		if (null !== $parent_batch_id || null !== $parent_member) {
			if (null === $parent_batch_id || null === $parent_member || '' === $parent_member) {
				throw new InvalidArgumentException('A nested batch names both its parent batch and the member that holds it.');
			}

			$parent = self::find($parent_batch_id);

			if (null === $parent || null !== $parent->getFinishedAT()) {
				throw new InvalidArgumentException(\sprintf('The batch "%s" is not one a running member belongs to: it is unknown or finished.', $parent_batch_id));
			}

			$depth = $parent->getDepth() + 1;

			if ($depth > self::NESTING_DEPTH_MAX) {
				throw new InvalidArgumentException(\sprintf(
					'The member "%s" of the batch "%s" nests a batch %d deep, deeper than the %d allowed: a member that keeps nesting batches.',
					$parent_member,
					$parent_batch_id,
					$depth,
					self::NESTING_DEPTH_MAX
				));
			}
		}

		$members = [];

		foreach ($workers as $key => $worker) {
			$members[] = [
				'key'     => (string) $key,
				'worker'  => $worker::getName(),
				'payload' => $worker->getPayload(),
			];
		}

		$batch = new OZJobBatch();

		if (null !== $name) {
			$batch->setName($name);
		}

		$batch->setQueue($queue_name)
			->setStore($store_name)
			->setDispatcher($dispatcher)
			->setConcurrency($concurrency)
			// Kept only where they wait for room: without a concurrency all start now.
			->setMembers(null === $concurrency ? [] : $members)
			->setStartCount(null === $concurrency ? \count($members) : 0)
			->setParentID($parent_batch_id)
			->setParentMember($parent_member)
			->setDepth($depth)
			->save();

		$batch_id = (string) $batch->getID();

		// Empty batch -- immediately mark finished.
		if ([] === $members) {
			self::finishIfSettled($batch_id);

			return self::find($batch_id) ?? $batch;
		}

		if (null === $concurrency) {
			foreach ($members as $member) {
				self::startMember($batch, $member);
			}
		} else {
			self::fill($batch_id);
		}

		return self::find($batch_id) ?? $batch;
	}

	/**
	 * Creates a batch the member a running job works for holds: the member is settled only once
	 * this batch has finished, as well as its own jobs. Called from the running job's worker, before
	 * it returns. The batch takes the running job's queue and store, and its batch's dispatcher
	 * unless given one.
	 *
	 * @param JobContractInterface              $from        the running job
	 * @param array<array-key, WorkerInterface> $workers     the nested batch's members' workers
	 * @param null|string                       $name        a human-readable name
	 * @param null|int                          $concurrency at most this many of them running at once
	 * @param null|string                       $dispatcher  what writes their jobs; the running job's
	 *                                                       batch's when null
	 *
	 * @throws InvalidArgumentException when the running job belongs to no batch, or nests too deep
	 */
	public static function nest(
		JobContractInterface $from,
		array $workers,
		?string $name = null,
		?int $concurrency = null,
		?string $dispatcher = null,
	): OZJobBatch {
		$batch_id = $from->getBatchId();
		$batch    = null === $batch_id ? null : self::find($batch_id);
		$member   = $from->getMember();

		if (null === $batch_id || null === $batch || null === $member) {
			throw new InvalidArgumentException(\sprintf('The job "%s" belongs to no batch member.', $from->getRef()));
		}

		return self::create(
			$workers,
			$from->getQueue(),
			$name,
			$from->getStore()->getName(),
			$concurrency,
			$dispatcher ?? $batch->getDispatcher(),
			$batch_id,
			$member
		);
	}

	/**
	 * Adds a job to the member a running job works for: the member is settled only once this one
	 * is too. Called from the running job's worker, before it returns, so the member never looks
	 * settled in between. Written by the batch's dispatcher, to the running job's store.
	 *
	 * @param JobContractInterface $from       the running job
	 * @param WorkerInterface      $worker     the follow-up's worker
	 * @param null|int             $run_after  not run before this Unix timestamp (a wait)
	 * @param null|string          $queue_name its queue; the running job's when null
	 *
	 * @throws InvalidArgumentException when the running job belongs to no batch
	 */
	public static function follow(
		JobContractInterface $from,
		WorkerInterface $worker,
		?int $run_after = null,
		?string $queue_name = null,
	): void {
		$batch_id = $from->getBatchId();
		$batch    = null === $batch_id ? null : self::find($batch_id);

		if (null === $batch_id || null === $batch) {
			throw new InvalidArgumentException(\sprintf('The job "%s" belongs to no batch.', $from->getRef()));
		}

		$job = self::job(
			$worker::getName(),
			$worker->getPayload(),
			$queue_name ?? $from->getQueue(),
			$batch_id,
			$from->getMember()
		)->setRunAfter($run_after);

		self::dispatcher($batch)->dispatch($job, $from->getStore());
	}

	/**
	 * Get batch progress counts.
	 *
	 * Returns an associative array with one entry per {@link JobState} name
	 * plus a `total` key. Non-terminal states reflect live job counts.
	 *
	 * @param string $batch_id the batch ID (oz_job_batches.id)
	 *
	 * @return array{total: int, pending: int, running: int, done: int, failed: int, cancelled: int, dead_letter: int}
	 */
	public static function progress(string $batch_id): array
	{
		$progress = [
			'total'       => 0,
			'pending'     => 0,
			'running'     => 0,
			'done'        => 0,
			'failed'      => 0,
			'cancelled'   => 0,
			'dead_letter' => 0,
		];

		if (null === self::find($batch_id)) {
			return $progress;
		}

		// Collect from every registered store -- batch jobs may live in any store.
		foreach (JobsManager::getStores() as $store) {
			foreach ($store->listByBatch($batch_id) as $job) {
				++$progress['total'];
				++$progress[self::stateKey($job->getState())];
			}
		}

		return $progress;
	}

	/**
	 * Returns true when the batch has been marked finished.
	 *
	 * This reflects the persisted `batch_finished_at` timestamp. The batch is
	 * marked finished by {@link onJobSettled()} once all members have settled.
	 *
	 * @param string $batch_id the batch ID (oz_job_batches.id)
	 */
	public static function isFinished(string $batch_id): bool
	{
		$batch = self::find($batch_id);

		return null !== $batch && null !== $batch->getFinishedAT();
	}

	/**
	 * Called by {@link JobsManager} after a job belonging to a batch settles.
	 *
	 * Starts the next members where the batch has room, then, when every member has settled, marks
	 * the batch finished and fires {@link BatchFinished}.
	 *
	 * @param string $batch_id the oz_job_batches.id FK value stored on the settled job
	 *
	 * @internal only called from JobsManager
	 */
	public static function onJobSettled(string $batch_id): void
	{
		$batch = self::find($batch_id);

		if (null === $batch) {
			return;
		}

		if (null !== $batch->getConcurrency()) {
			self::fill($batch_id);
		}

		self::finishIfSettled($batch_id);
	}

	/**
	 * Starts as many of a batch's waiting members as it has room for, one process at a time.
	 *
	 * A process asks for a look (`refill`) and takes the right to start members (`lock_until`, a
	 * lease). One that cannot take it leaves: the one holding it looks again before it lets go, so
	 * a member settling meanwhile is never missed, and two processes never both count the room.
	 */
	private static function fill(string $batch_id): void
	{
		new OZJobBatchesQuery()
			->whereIdIs($batch_id)
			->update([OZJobBatch::COL_REFILL => true])
			->execute();

		for ($round = 0; $round < self::START_ROUNDS_MAX; ++$round) {
			if (!self::takeStartLease($batch_id)) {
				return;
			}

			try {
				self::startWaitingMembers($batch_id);
			} finally {
				new OZJobBatchesQuery()
					->whereIdIs($batch_id)
					->update([OZJobBatch::COL_LOCK_UNTIL => null])
					->execute();
			}

			if (!self::find($batch_id)?->getRefill()) {
				return;
			}
		}
	}

	/**
	 * Takes the right to start a batch's members, when no live process holds it; clears the request
	 * for a look, since the taker is about to look.
	 */
	private static function takeStartLease(string $batch_id): bool
	{
		$now    = \time();
		$values = [
			OZJobBatch::COL_LOCK_UNTIL => $now + self::START_LEASE,
			OZJobBatch::COL_REFILL     => false,
		];

		$taken = new OZJobBatchesQuery()
			->whereIdIs($batch_id)
			->whereLockUntilIsNull()
			->update($values)
			->execute();

		if ($taken > 0) {
			return true;
		}

		// A lease its holder outlived.
		return new OZJobBatchesQuery()
			->whereIdIs($batch_id)
			->whereLockUntilIsLt($now)
			->update($values)
			->execute() > 0;
	}

	/**
	 * Starts the waiting members there is room for. A started member is running until it has a job
	 * and every job of it has settled: one whose first job is not written yet (a dispatcher's
	 * transaction still open) holds its place.
	 */
	private static function startWaitingMembers(string $batch_id): void
	{
		$batch = self::find($batch_id);

		if (null === $batch || null !== $batch->getFinishedAT()) {
			return;
		}

		$members = $batch->getMembers();
		$started = $batch->getStartCount();
		$room    = (int) $batch->getConcurrency() - self::runningMembers($batch, \array_slice($members, 0, $started));

		for (; $room > 0 && $started < \count($members); --$room) {
			self::startMember($batch, (array) $members[$started]);

			++$started;

			new OZJobBatchesQuery()
				->whereIdIs($batch_id)
				->update([OZJobBatch::COL_START_COUNT => $started])
				->execute();
		}
	}

	/**
	 * How many of the started members are still running.
	 *
	 * @param list<mixed> $started
	 */
	private static function runningMembers(OZJobBatch $batch, array $started): int
	{
		$seen = [];
		$open = [];

		foreach (JobsManager::getStore($batch->getStore())->listByBatch((string) $batch->getID()) as $job) {
			$key        = (string) $job->getMember();
			$seen[$key] = true;

			if (!\in_array($job->getState(), self::TERMINAL_STATES, true)) {
				$open[$key] = true;
			}
		}

		foreach (self::openNestedMembers((string) $batch->getID()) as $key) {
			$open[$key] = true;
		}

		$running = 0;

		foreach ($started as $member) {
			$key = (string) (((array) $member)['key'] ?? '');

			if (!isset($seen[$key]) || isset($open[$key])) {
				++$running;
			}
		}

		return $running;
	}

	/**
	 * The keys of the members of a batch holding a nested batch that has not finished.
	 *
	 * @return list<string>
	 */
	private static function openNestedMembers(string $batch_id): array
	{
		$keys = [];

		$nested = new OZJobBatchesQuery()
			->whereParentIdIs($batch_id)
			->whereFinishedAtIsNull()
			->find()
			->fetchAllClass();

		foreach ($nested as $child) {
			$keys[] = (string) $child->getParentMember();
		}

		return $keys;
	}

	/**
	 * Writes a member's first job.
	 *
	 * @param array<array-key, mixed> $member
	 */
	private static function startMember(OZJobBatch $batch, array $member): void
	{
		$job = self::job(
			(string) ($member['worker'] ?? ''),
			(array) ($member['payload'] ?? []),
			$batch->getQueue(),
			(string) $batch->getID(),
			(string) ($member['key'] ?? '')
		);

		self::dispatcher($batch)->dispatch($job, JobsManager::getStore($batch->getStore()));
	}

	/**
	 * Marks the batch finished and fires {@link BatchFinished} when every member has settled: every
	 * member started, and every job of the batch in a terminal state.
	 */
	private static function finishIfSettled(string $batch_id): void
	{
		$batch = self::find($batch_id);

		if (null === $batch || null !== $batch->getFinishedAT()) {
			return;
		}

		$members = $batch->getMembers();

		if (null !== $batch->getConcurrency() && ($batch->getStartCount() < \count($members) || self::runningMembers($batch, $members) > 0)) {
			return;
		}

		if ([] !== self::openNestedMembers($batch_id)) {
			return; // a member's nested batch still running
		}

		$jobs = ['total' => 0, 'done' => 0, 'failed' => 0, 'cancelled' => 0, 'dead_letter' => 0];

		foreach (JobsManager::getStore($batch->getStore())->listByBatch($batch_id) as $job) {
			$state = $job->getState();

			if (!\in_array($state, self::TERMINAL_STATES, true)) {
				return; // batch still in progress
			}

			++$jobs['total'];
			++$jobs[self::stateKey($state)];
		}

		// An atomic UPDATE WHERE finished_at IS NULL, so only one of two processes settling the last
		// jobs at once fires the event.
		$now      = \time();
		$affected = new OZJobBatchesQuery()
			->whereIdIs($batch_id)
			->whereFinishedAtIsNull()
			->update([OZJobBatch::COL_FINISHED_AT => (string) $now])
			->execute();

		if ($affected <= 0) {
			return;
		}

		new BatchFinished(
			$batch_id,
			$batch->getName(),
			$jobs['total'] > $jobs['done'],
			$now,
			null === $batch->getConcurrency() ? $batch->getStartCount() : \count($members),
			$jobs
		)->dispatch();

		// The member holding this batch may be settled now: the parent's own settle check, on the
		// same path a job of it settling takes.
		$parent_id = $batch->getParentID();

		if (null !== $parent_id) {
			self::onJobSettled($parent_id);
		}
	}

	/**
	 * A job of a batch's member.
	 *
	 * @param array<array-key, mixed> $payload
	 */
	private static function job(string $worker, array $payload, string $queue, string $batch_id, ?string $member): JobInterface
	{
		return new Job(Keys::id64(), $worker, $payload)
			->setQueue($queue)
			->setName($worker)
			->setBatchId($batch_id)
			->setMember($member);
	}

	/**
	 * The batch's dispatcher, built anew.
	 */
	private static function dispatcher(OZJobBatch $batch): BatchDispatcherInterface
	{
		$class = $batch->getDispatcher() ?? StoreBatchDispatcher::class;

		self::assertDispatcher($class);

		/** @var class-string<BatchDispatcherInterface> $class */
		return new $class();
	}

	/**
	 * @throws InvalidArgumentException when the class is no batch dispatcher
	 */
	private static function assertDispatcher(string $class): void
	{
		if (!\is_subclass_of($class, BatchDispatcherInterface::class)) {
			throw new InvalidArgumentException(\sprintf(
				'"%s" is no batch dispatcher: it must implement %s.',
				$class,
				BatchDispatcherInterface::class
			));
		}
	}

	/**
	 * The key a state is counted under.
	 *
	 * @return 'cancelled'|'dead_letter'|'done'|'failed'|'pending'|'running'
	 */
	private static function stateKey(JobState $state): string
	{
		return match ($state) {
			JobState::PENDING     => 'pending',
			JobState::RUNNING     => 'running',
			JobState::DONE        => 'done',
			JobState::FAILED      => 'failed',
			JobState::CANCELLED   => 'cancelled',
			JobState::DEAD_LETTER => 'dead_letter',
		};
	}

	private static function find(string $batch_id): ?OZJobBatch
	{
		return new OZJobBatchesQuery()->whereIdIs($batch_id)->find()->fetchClass();
	}
}
