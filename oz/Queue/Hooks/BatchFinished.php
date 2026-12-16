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

namespace OZONE\Core\Queue\Hooks;

use PHPUtils\Events\Event;

/**
 * Class BatchFinished.
 *
 * Fired once, when every member of a batch has settled: every job of it, its chained and follow-up
 * jobs included, is in a terminal state (DONE, FAILED, DEAD_LETTER or CANCELLED), and, for a batch
 * with a concurrency, every member was started. At least one job may have failed.
 */
final class BatchFinished extends Event
{
	/**
	 * BatchFinished constructor.
	 *
	 * @param string             $batch_id    the batch's id
	 * @param null|string        $name        the name it was created with
	 * @param bool               $has_error   whether any job of it ended in a state other than DONE
	 * @param int                $finished_at when it finished, a Unix timestamp
	 * @param int                $members     how many members it had
	 * @param array<string, int> $jobs        its jobs by state (`done`, `failed`, `cancelled`,
	 *                                        `dead_letter`) and in all (`total`)
	 */
	public function __construct(
		public readonly string $batch_id,
		public readonly ?string $name,
		public readonly bool $has_error,
		public readonly int $finished_at,
		public readonly int $members,
		public readonly array $jobs,
	) {}
}
