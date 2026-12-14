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

namespace OZONE\Core\Cli\Server;

use JsonException;
use OZONE\Core\Cli\Server\Interfaces\HostInterface;
use Throwable;

/**
 * Class ProvisionManifest.
 *
 * What a provision run installed, recorded on the host.
 *
 * It is the difference between a script that can be re-run and one that cannot: a second run is a
 * diff against this file, and nothing the manifest does not claim is ever touched or removed. It is
 * also how an operator finds out what OZone put on a server months later.
 */
final class ProvisionManifest
{
	public const string DEFAULT_PATH = '/etc/ozone/provision.json';

	/** @var array<string, array{at: int, version: string, commands: list<string>}> */
	private array $steps = [];

	private function __construct(
		public readonly string $path,
		private readonly HostInterface $host,
		public readonly array $loaded = [],
	) {
		/** @var array<string, array{at: int, version: string, commands: list<string>}> $steps */
		$steps       = \is_array($loaded['steps'] ?? null) ? $loaded['steps'] : [];
		$this->steps = $steps;
	}

	/**
	 * Reads the manifest of a host (this machine by default), empty when there is none.
	 */
	public static function load(string $path = self::DEFAULT_PATH, ?HostInterface $host = null): self
	{
		$host ??= new LocalHost();
		$data   = [];

		try {
			$content = $host->readFile($path);

			if (null !== $content) {
				$decoded = \json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
				$data    = \is_array($decoded) ? $decoded : [];
			}
		} catch (JsonException|Throwable) {
			// A manifest we cannot read is treated as absent: a run then re-checks the host itself
			// rather than refusing to work.
			$data = [];
		}

		return new self($path, $host, $data);
	}

	/**
	 * Whether a step was recorded as done by an earlier run.
	 */
	public function has(string $step): bool
	{
		return isset($this->steps[$step]);
	}

	/**
	 * The step names this manifest claims.
	 *
	 * @return list<string>
	 */
	public function steps(): array
	{
		return \array_keys($this->steps);
	}

	/**
	 * When a step was recorded, or null.
	 */
	public function at(string $step): ?int
	{
		return $this->steps[$step]['at'] ?? null;
	}

	/**
	 * Records a step as done.
	 *
	 * @param list<string> $commands the commands that were run
	 */
	public function record(ProvisionStep $step, array $commands): self
	{
		$this->steps[$step->name] = [
			'at'       => \time(),
			'version'  => OZ_OZONE_VERSION,
			'commands' => $commands,
		];

		return $this;
	}

	/**
	 * Drops a step's record, once what it put on the host is taken away again: a later run then
	 * applies it anew rather than skipping what is no longer there.
	 */
	public function forget(string $step): self
	{
		unset($this->steps[$step]);

		return $this;
	}

	/**
	 * Writes the manifest, creating its directory.
	 *
	 * @return bool false when the file could not be written (a run without root, typically)
	 */
	public function save(): bool
	{
		try {
			$json = \json_encode([
				'ozone'   => OZ_OZONE_VERSION,
				'updated' => \time(),
				'steps'   => $this->steps,
			], \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
		} catch (JsonException) {
			return false;
		}

		return $this->host->writeFile($this->path, $json . \PHP_EOL);
	}
}
