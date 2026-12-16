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

namespace OZONE\Tests\Queue;

use Closure;
use InvalidArgumentException;
use Override;
use OZONE\Core\App\Keys;
use OZONE\Core\Queue\BatchManager;
use OZONE\Core\Queue\Hooks\BatchFinished;
use OZONE\Core\Queue\Interfaces\JobContractInterface;
use OZONE\Core\Queue\Interfaces\JobInterface;
use OZONE\Core\Queue\Interfaces\JobStoreInterface;
use OZONE\Core\Queue\Job;
use OZONE\Core\Queue\JobsManager;
use OZONE\Core\Queue\JobState;
use OZONE\Core\Queue\Queue;
use OZONE\Core\Queue\StoreBatchDispatcher;
use OZONE\Core\Testing\IntegrationTestCase;
use OZONE\Tests\Support\BatchMemberWorker;
use OZONE\Tests\Support\HeldBatchDispatcher;
use OZONE\Tests\Support\NestingWorker;
use OZONE\Tests\Support\QueueOrderWorker;
use PHPUnit\Framework\Attributes\CoversClass;
use Throwable;

/**
 * Batches run on the database job store, their jobs run in this process.
 *
 * @internal
 */
#[CoversClass(BatchManager::class)]
final class BatchManagerTest extends IntegrationTestCase
{
	private JobStoreInterface $store;

	private string $queue;

	/** @var list<BatchFinished> */
	private array $finished = [];

	private ?Closure $detach = null;

	#[Override]
	protected function setUp(): void
	{
		foreach ([BatchMemberWorker::class, NestingWorker::class, QueueOrderWorker::class] as $worker) {
			if (!isset(JobsManager::getWorkers()[$worker::getName()])) {
				JobsManager::registerWorker($worker);
			}
		}

		BatchMemberWorker::reset();
		HeldBatchDispatcher::reset();

		$this->store    = JobsManager::getStore(Queue::DEFAULT_STORE);
		$this->queue    = 'batch-' . \uniqid('', true);
		$this->finished = [];
		$this->detach   = BatchFinished::listen(function (BatchFinished $event): void {
			$this->finished[] = $event;
		});
	}

	#[Override]
	protected function tearDown(): void
	{
		if (null !== $this->detach) {
			($this->detach)();
		}

		foreach ($this->store->list($this->queue, null, null, null, 1, 1000) as $job) {
			try {
				$this->store->delete($job);
			} catch (Throwable) {
				// best effort
			}
		}
	}

	public function testWithoutAConcurrencyEveryMemberStartsAtOnce(): void
	{
		$batch = BatchManager::create([
			new BatchMemberWorker('a'),
			new BatchMemberWorker('b'),
			new BatchMemberWorker('c'),
		], $this->queue, 'all-at-once');

		self::assertCount(3, $this->pending());

		$this->runPending();

		self::assertSame(['a:0', 'b:0', 'c:0'], BatchMemberWorker::ran());
		self::assertTrue(BatchManager::isFinished((string) $batch->getID()));
		self::assertCount(1, $this->finished);
	}

	public function testAConcurrencyRunsAtMostThatManyMembersAtOnce(): void
	{
		BatchManager::create([
			'm1' => new BatchMemberWorker('a'),
			'm2' => new BatchMemberWorker('b'),
			'm3' => new BatchMemberWorker('c'),
			'm4' => new BatchMemberWorker('d'),
			'm5' => new BatchMemberWorker('e'),
		], $this->queue, concurrency: 2);

		self::assertSame(['m1', 'm2'], $this->pendingMembers());

		// Settling one member starts the next, in order, and never more than two are open.
		$this->runOne('m1');
		self::assertSame(['m2', 'm3'], $this->pendingMembers());

		$this->runOne('m3');
		self::assertSame(['m2', 'm4'], $this->pendingMembers());
		self::assertSame([], $this->finished);

		$this->runPending();

		self::assertSame(['a:0', 'c:0', 'b:0', 'd:0', 'e:0'], BatchMemberWorker::ran());
		self::assertCount(1, $this->finished);
		self::assertSame(5, $this->event()->members);
	}

	public function testAMemberIsSettledOnlyOnceItsFollowUpsAre(): void
	{
		$batch = BatchManager::create([
			'first'  => new BatchMemberWorker('a', 2),
			'second' => new BatchMemberWorker('b'),
		], $this->queue, concurrency: 1);

		$this->runOne('first');

		// Its first job is done, but it added one more, to run later: the member is still running.
		$pending = $this->pending();
		self::assertCount(1, $pending);
		self::assertSame('first', $pending[0]->getMember());
		self::assertGreaterThan(\time(), (int) $pending[0]->getRunAfter());
		self::assertFalse(BatchManager::isFinished((string) $batch->getID()));

		$this->runOne('first');
		self::assertSame(['first'], $this->pendingMembers());

		$this->runOne('first');
		self::assertSame(['second'], $this->pendingMembers());

		$this->runPending();

		self::assertSame(['a:2', 'a:1', 'a:0', 'b:0'], BatchMemberWorker::ran());
		self::assertCount(1, $this->finished);
		self::assertSame(['total' => 4, 'done' => 4, 'failed' => 0, 'cancelled' => 0, 'dead_letter' => 0], $this->event()->jobs);
	}

	public function testWithoutAConcurrencyAFollowUpStillHoldsTheBatch(): void
	{
		$batch = BatchManager::create([new BatchMemberWorker('a', 1)], $this->queue);

		$this->runOne('0');

		self::assertFalse(BatchManager::isFinished((string) $batch->getID()));
		self::assertSame([], $this->finished);

		$this->runPending();

		self::assertTrue(BatchManager::isFinished((string) $batch->getID()));
		self::assertCount(1, $this->finished);
	}

	public function testAChainedJobWorksForTheSameMember(): void
	{
		BatchManager::create(['only' => new BatchMemberWorker('a')], $this->queue, concurrency: 1);

		$first = $this->pending()[0];
		$first->setChain([['worker' => BatchMemberWorker::NAME, 'payload' => ['label' => 'chained']]])->save();

		$this->runOne('only');

		self::assertSame(['only'], $this->pendingMembers());
		self::assertSame([], $this->finished);

		$this->runPending();

		self::assertSame(['a:0', 'chained:0'], BatchMemberWorker::ran());
		self::assertCount(1, $this->finished);
	}

	public function testADispatcherWritesTheJobsAndAMemberNotWrittenYetHoldsItsPlace(): void
	{
		BatchManager::create([
			'a' => new BatchMemberWorker('a'),
			'b' => new BatchMemberWorker('b'),
			'c' => new BatchMemberWorker('c'),
			'd' => new BatchMemberWorker('d'),
		], $this->queue, concurrency: 2, dispatcher: HeldBatchDispatcher::class);

		// Nothing is in the store until the dispatcher writes it.
		self::assertSame([], $this->pending());
		self::assertSame(['a', 'b'], $this->heldMembers());

		// "b" is started though its job is not written yet: it keeps its place, so "a" settling
		// makes room for one member, not two.
		HeldBatchDispatcher::commit('a');
		$this->runOne('a');

		self::assertSame(['b', 'c'], $this->heldMembers());
		self::assertSame([], $this->finished);

		for ($round = 0; $round < 4 && [] !== HeldBatchDispatcher::held(); ++$round) {
			HeldBatchDispatcher::commit();
			$this->runPending();
		}

		self::assertSame(['a:0', 'b:0', 'c:0', 'd:0'], BatchMemberWorker::ran());
		self::assertCount(1, $this->finished);
	}

	public function testAFollowUpGoesThroughTheDispatcher(): void
	{
		BatchManager::create([new BatchMemberWorker('a', 1)], $this->queue, dispatcher: HeldBatchDispatcher::class);

		HeldBatchDispatcher::commit();
		$this->runOne('0');

		$held = HeldBatchDispatcher::held();

		self::assertCount(1, $held);
		self::assertSame('0', $held[0]->getMember());
		self::assertSame(['label' => 'a', 'follow' => 0, 'wait' => 600], $held[0]->getPayload());
		self::assertGreaterThan(\time(), (int) $held[0]->getRunAfter());
	}

	public function testBatchFinishedCarriesTheBatchsValues(): void
	{
		$batch = BatchManager::create([
			'kept'    => new BatchMemberWorker('a'),
			'dropped' => new BatchMemberWorker('b'),
		], $this->queue, 'values', concurrency: 1);

		$this->runOne('kept');

		self::assertTrue(JobsManager::cancel($this->pending()[0]));

		self::assertCount(1, $this->finished);

		$event = $this->event();

		self::assertSame((string) $batch->getID(), $event->batch_id);
		self::assertSame('values', $event->name);
		self::assertTrue($event->has_error);
		self::assertSame(2, $event->members);
		self::assertSame(['total' => 2, 'done' => 1, 'failed' => 0, 'cancelled' => 1, 'dead_letter' => 0], $event->jobs);
		self::assertEqualsWithDelta(\time(), $event->finished_at, 5);
	}

	public function testAMemberHoldingANestedBatchKeepsItsPlaceUntilItFinishes(): void
	{
		$outer = BatchManager::create([
			'a' => new NestingWorker(['x', 'y']),
			'b' => new BatchMemberWorker('b'),
		], $this->queue, 'outer', concurrency: 1);

		// "a" is done with its own job, but its nested batch runs: "b" waits.
		$this->runOne('a');
		self::assertSame(['x'], $this->pendingMembers());

		$this->runOne('x');
		self::assertSame(['y'], $this->pendingMembers());

		// The nested batch finishing settles "a", which starts "b".
		$this->runOne('y');
		self::assertSame(['b'], $this->pendingMembers());

		$this->runOne('b');

		self::assertSame(['x:0', 'y:0', 'b:0'], BatchMemberWorker::ran());
		self::assertSame(['nested', 'outer'], \array_map(static fn (BatchFinished $e): ?string => $e->name, $this->finished));
		self::assertTrue(BatchManager::isFinished((string) $outer->getID()));
	}

	public function testABatchWithoutAConcurrencyWaitsForItsNestedBatches(): void
	{
		$outer = BatchManager::create(['a' => new NestingWorker(['x'])], $this->queue, 'outer');

		$this->runOne('a');

		self::assertFalse(BatchManager::isFinished((string) $outer->getID()));
		self::assertSame([], $this->finished);

		$this->runOne('x');

		self::assertTrue(BatchManager::isFinished((string) $outer->getID()));
		self::assertCount(2, $this->finished);
	}

	public function testNestingIsBoundedInDepth(): void
	{
		$parent = BatchManager::create(['m' => new BatchMemberWorker('root')], $this->queue);

		for ($depth = 1; $depth <= BatchManager::NESTING_DEPTH_MAX; ++$depth) {
			$parent = BatchManager::create(['m' => new BatchMemberWorker('d' . $depth)], $this->queue, parent_batch_id: (string) $parent->getID(), parent_member: 'm');

			self::assertSame($depth, $parent->getDepth());
		}

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('deeper than the 16 allowed');

		BatchManager::create(['m' => new BatchMemberWorker('too-deep')], $this->queue, parent_batch_id: (string) $parent->getID(), parent_member: 'm');
	}

	public function testANestedBatchNamesBothItsParentAndTheMember(): void
	{
		$parent = BatchManager::create(['m' => new BatchMemberWorker('root')], $this->queue);

		$this->expectException(InvalidArgumentException::class);

		BatchManager::create([new BatchMemberWorker('a')], $this->queue, parent_batch_id: (string) $parent->getID());
	}

	public function testAnEmptyBatchFinishesAtOnce(): void
	{
		$batch = BatchManager::create([], $this->queue, 'empty', concurrency: 3);

		self::assertTrue(BatchManager::isFinished((string) $batch->getID()));
		self::assertCount(1, $this->finished);
		self::assertSame(0, $this->event()->members);
		self::assertFalse($this->event()->has_error);
	}

	public function testItRefusesAConcurrencyBelowOne(): void
	{
		$this->expectException(InvalidArgumentException::class);

		BatchManager::create([new BatchMemberWorker('a')], $this->queue, concurrency: 0);
	}

	public function testItRefusesADispatcherThatIsNotOne(): void
	{
		$this->expectException(InvalidArgumentException::class);

		BatchManager::create([new BatchMemberWorker('a')], $this->queue, dispatcher: self::class);
	}

	public function testAFollowUpNeedsABatch(): void
	{
		$job = $this->store->add(new Job(Keys::id64(), QueueOrderWorker::NAME)->setName(QueueOrderWorker::NAME)->setQueue($this->queue));

		$this->expectException(InvalidArgumentException::class);

		BatchManager::follow($job, new BatchMemberWorker('a'));
	}

	public function testTheDefaultDispatcherWritesToTheStore(): void
	{
		$job = new Job(Keys::id64(), QueueOrderWorker::NAME)->setName(QueueOrderWorker::NAME)->setQueue($this->queue);

		new StoreBatchDispatcher()->dispatch($job, $this->store);

		self::assertNotNull($this->store->get($job->getRef()));
	}

	/**
	 * The one BatchFinished heard.
	 */
	private function event(): BatchFinished
	{
		self::assertCount(1, $this->finished);

		return $this->finished[0];
	}

	/**
	 * The queue's pending jobs, oldest first, those waiting to run later included.
	 *
	 * @return list<JobContractInterface>
	 */
	private function pending(): array
	{
		return \array_values($this->store->list($this->queue, null, JobState::PENDING, null, 1, 1000));
	}

	/**
	 * The members of the jobs the held dispatcher has not written yet, in the order it was given them.
	 *
	 * @return list<null|string>
	 */
	private function heldMembers(): array
	{
		return \array_map(static fn (JobInterface $job): ?string => $job->getMember(), HeldBatchDispatcher::held());
	}

	/**
	 * The members of the pending jobs, sorted.
	 *
	 * @return list<null|string>
	 */
	private function pendingMembers(): array
	{
		$members = \array_map(static fn (JobContractInterface $job): ?string => $job->getMember(), $this->pending());

		\sort($members);

		return $members;
	}

	/**
	 * Runs the pending job of a member: one, whatever its wait, as a run would once the wait is over.
	 */
	private function runOne(string $member): void
	{
		foreach ($this->pending() as $job) {
			if ($member === $job->getMember()) {
				JobsManager::runJob($job);

				return;
			}
		}

		self::fail(\sprintf('No pending job for the member "%s".', $member));
	}

	/**
	 * Runs pending jobs, oldest first, until none is left.
	 */
	private function runPending(): void
	{
		for ($round = 0; $round < 50; ++$round) {
			$pending = $this->pending();

			if ([] === $pending) {
				return;
			}

			JobsManager::runJob($pending[0]);
		}

		self::fail('The queue did not empty.');
	}
}
