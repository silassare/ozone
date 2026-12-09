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

use OZONE\Core\Cli\Server\Interfaces\HostInterface;

/**
 * What a host is, as a person choosing where to run a project asks: its system, its size, and the
 * PHP and Node it has. Read on the host itself, so over SSH it is the server's and not the machine
 * running `oz`. Each fact is null where the host does not say.
 */
final readonly class HostFacts
{
	/**
	 * @param null|string $system the system's name and release, from `/etc/os-release`
	 * @param null|int    $cpus   the processors it has
	 * @param null|int    $memory its memory, in bytes
	 * @param null|string $php    the version of its `php`, none installed when null
	 * @param null|string $node   the version of its `node`, without the `v`, none installed when null
	 */
	public function __construct(
		public ?string $system,
		public ?int $cpus,
		public ?int $memory,
		public ?string $php,
		public ?string $node,
	) {}

	/**
	 * Reads the facts of a host.
	 */
	public static function of(HostInterface $host): self
	{
		return new self(
			self::system((string) $host->readFile('/etc/os-release')),
			self::number(self::output($host, 'nproc')),
			self::memory((string) $host->readFile('/proc/meminfo')),
			self::output($host, 'php -r \'echo PHP_VERSION;\''),
			null === ($node = self::output($host, 'node --version')) ? null : \ltrim($node, 'v'),
		);
	}

	/**
	 * The facts as `oz server status --json` answers them.
	 *
	 * @return array{system: null|string, cpus: null|int, memory: null|int, php: null|string, node: null|string}
	 */
	public function toArray(): array
	{
		return [
			'system' => $this->system,
			'cpus'   => $this->cpus,
			'memory' => $this->memory,
			'php'    => $this->php,
			'node'   => $this->node,
		];
	}

	/**
	 * The system's name from an `os-release` file: its `PRETTY_NAME`, else its `NAME` and
	 * `VERSION_ID`.
	 */
	public static function system(string $os_release): ?string
	{
		$values = [];

		foreach (\explode("\n", $os_release) as $line) {
			if (\preg_match('~^([A-Z_]+)=(.*)$~', \trim($line), $m)) {
				$values[$m[1]] = \trim($m[2], '"\'');
			}
		}

		if (!empty($values['PRETTY_NAME'])) {
			return $values['PRETTY_NAME'];
		}

		if (!empty($values['NAME'])) {
			return \trim($values['NAME'] . ' ' . ($values['VERSION_ID'] ?? ''));
		}

		return null;
	}

	/**
	 * The memory in bytes from a `/proc/meminfo` file, which counts it in kibibytes.
	 */
	public static function memory(string $meminfo): ?int
	{
		return \preg_match('~^MemTotal:\s+(\d+)\s*kB~m', $meminfo, $m) ? (int) $m[1] * 1024 : null;
	}

	/**
	 * What a command prints, trimmed, or null where it fails or prints nothing.
	 */
	private static function output(HostInterface $host, string $command): ?string
	{
		$output = '';

		if (0 !== $host->run($command . ' 2>/dev/null', $output)) {
			return null;
		}

		$output = \trim($output);

		return '' === $output ? null : $output;
	}

	private static function number(?string $value): ?int
	{
		return null !== $value && \ctype_digit($value) ? (int) $value : null;
	}
}
