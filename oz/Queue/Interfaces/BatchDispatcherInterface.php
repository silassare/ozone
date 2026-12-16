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

namespace OZONE\Core\Queue\Interfaces;

/**
 * Interface BatchDispatcherInterface.
 *
 * Writes the jobs of a batch: its members' first jobs when they start, and the follow-up jobs a
 * member adds. The default writes each to the batch's store; one of a project's can write them
 * where it chooses, in its own transaction, as long as each ends up in that store.
 *
 * Named by its class on the batch, and built with no argument wherever a member is started: in the
 * process that created the batch, and in the worker whose job let the next member start.
 */
interface BatchDispatcherInterface
{
	/**
	 * Writes a job of the batch.
	 *
	 * @param JobInterface      $job   the job, its batch and member already set
	 * @param JobStoreInterface $store the batch's store
	 */
	public function dispatch(JobInterface $job, JobStoreInterface $store): void;
}
