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

namespace OZONE\Tests\Support;

use Override;
use OZONE\Core\Queue\Interfaces\BatchDispatcherInterface;
use OZONE\Core\Queue\Interfaces\JobInterface;
use OZONE\Core\Queue\Interfaces\JobStoreInterface;

/**
 * A batch dispatcher that holds the jobs it is given until told to write them, as a caller's
 * transaction would until it commits.
 *
 * @internal
 */
final class HeldBatchDispatcher implements BatchDispatcherInterface
{
	/**
	 * @var list<array{JobInterface, JobStoreInterface}>
	 */
	private static array $held = [];

	/**
	 * The jobs given and not written yet.
	 *
	 * @return list<JobInterface>
	 */
	public static function held(): array
	{
		return \array_map(static fn (array $entry): JobInterface => $entry[0], self::$held);
	}

	/**
	 * Writes the jobs held, in the order they were given: all of them, or those of one member.
	 */
	public static function commit(?string $member = null): void
	{
		$kept = [];

		foreach (self::$held as [$job, $store]) {
			if (null === $member || $member === $job->getMember()) {
				$store->add($job);
			} else {
				$kept[] = [$job, $store];
			}
		}

		self::$held = $kept;
	}

	public static function reset(): void
	{
		self::$held = [];
	}

	#[Override]
	public function dispatch(JobInterface $job, JobStoreInterface $store): void
	{
		self::$held[] = [$job, $store];
	}
}
