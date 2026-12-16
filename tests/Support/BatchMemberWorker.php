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
 * A batch member's worker whose work spans several jobs: each run adds one more job to its member,
 * scheduled later, until it has none left to add.
 *
 * @internal
 */
final class BatchMemberWorker implements WorkerInterface
{
	public const string NAME = 'batch-member-test-worker';

	/**
	 * Each run, as `label:follow-ups left`, in order.
	 *
	 * @var string[]
	 */
	private static array $ran = [];

	/**
	 * @param string $label  names the member
	 * @param int    $follow how many more jobs the member has after this one
	 * @param int    $wait   how many seconds a follow-up waits before it may run
	 */
	public function __construct(
		private readonly string $label,
		private readonly int $follow = 0,
		private readonly int $wait = 600,
	) {}

	/**
	 * @return string[]
	 */
	public static function ran(): array
	{
		return self::$ran;
	}

	public static function reset(): void
	{
		self::$ran = [];
	}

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
		self::$ran[] = $this->label . ':' . $this->follow;

		if ($this->follow > 0) {
			BatchManager::follow($job_contract, new self($this->label, $this->follow - 1, $this->wait), \time() + $this->wait);
		}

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
		return new self((string) ($payload['label'] ?? ''), (int) ($payload['follow'] ?? 0), (int) ($payload['wait'] ?? 600));
	}

	#[Override]
	public function getPayload(): array
	{
		return ['label' => $this->label, 'follow' => $this->follow, 'wait' => $this->wait];
	}
}
