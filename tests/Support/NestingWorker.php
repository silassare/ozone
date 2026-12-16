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
use OZONE\Core\Queue\BatchManager;
use OZONE\Core\Queue\Interfaces\JobContractInterface;
use OZONE\Core\Queue\Interfaces\WorkerInterface;
use OZONE\Core\Utils\JSONResult;

/**
 * A batch member's worker that holds a nested batch: one {@see BatchMemberWorker} per label, at
 * most one of them running at once.
 *
 * @internal
 */
final class NestingWorker implements WorkerInterface
{
	public const string NAME = 'batch-nesting-test-worker';

	/**
	 * @param string[] $labels the nested batch's members
	 */
	public function __construct(private readonly array $labels) {}

	#[Override]
	public static function getName(): string
	{
		return self::NAME;
	}

	#[Override]
	public function isAsync(): bool
	{
		return false;
	}

	#[Override]
	public function work(JobContractInterface $job_contract): static
	{
		$workers = [];

		foreach ($this->labels as $label) {
			$workers[$label] = new BatchMemberWorker($label);
		}

		BatchManager::nest($job_contract, $workers, 'nested', 1);

		return $this;
	}

	#[Override]
	public function getResult(): JSONResult
	{
		return new JSONResult()->setDone();
	}

	#[Override]
	public static function fromPayload(array $payload): static
	{
		return new self(\array_map(\strval(...), (array) ($payload['labels'] ?? [])));
	}

	#[Override]
	public function getPayload(): array
	{
		return ['labels' => $this->labels];
	}
}
