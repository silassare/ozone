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

use Override;
use OZONE\Core\Queue\Interfaces\BatchDispatcherInterface;
use OZONE\Core\Queue\Interfaces\JobInterface;
use OZONE\Core\Queue\Interfaces\JobStoreInterface;

/**
 * Class StoreBatchDispatcher.
 *
 * Writes a batch's job to the store at once: what a batch does when its caller names no dispatcher.
 */
final class StoreBatchDispatcher implements BatchDispatcherInterface
{
	#[Override]
	public function dispatch(JobInterface $job, JobStoreInterface $store): void
	{
		$store->add($job);
	}
}
