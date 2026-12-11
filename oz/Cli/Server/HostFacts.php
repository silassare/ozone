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
 * What a host is, as a person choosing where to run a project asks: its system, its size, the PHP
 * and Node it has, and the web servers and databases installed on it, with their versions. Read on
 * the host itself, so over SSH it is the server's and not the machine running `oz`. Each fact is
 * null where the host does not say.
 *
 * The machine's id tells whether two hosts are one machine: a server reached over SSH and the
 * machine running `oz` are the same one when their ids are equal, whatever address reaches it.
 */
final readonly class HostFacts
{
	/**
	 * How the version of each web server and database a provision installs is asked, by the name the
	 * provision gives it ({@see Provisioner::WEB_SERVERS}, {@see Provisioner::DATABASES}). The
	 * system directories are added to the search path, where a non-root shell may not have them.
	 *
	 * A database is asked of its server and never of its client, which a machine has without one:
	 * MySQL's daemon, and PostgreSQL's `postgres`, which Debian keeps out of the search path under
	 * `/usr/lib/postgresql/<major>/bin`, the newest major read where several are.
	 */
	public const array VERSION_COMMANDS = [
		'nginx'      => 'nginx -v 2>&1',
		'apache'     => 'apache2 -v 2>/dev/null || httpd -v',
		'caddy'      => 'caddy version',
		'mysql'      => 'mariadbd --version 2>/dev/null || mysqld --version',
		'postgresql' => 'postgres --version 2>/dev/null'
			. ' || "$(ls -d /usr/lib/postgresql/*/bin/postgres 2>/dev/null | sort -V | tail -n 1)" --version',
	];

	/**
	 * How each of {@see self::VERSION_COMMANDS} but MySQL writes its version, and the product it is.
	 */
	private const array VERSION_PATTERNS = [
		'nginx'      => ['~nginx/(\d+(?:\.\d+)+)~', 'nginx'],
		'apache'     => ['~Apache/(\d+(?:\.\d+)+)~', 'Apache'],
		'caddy'      => ['~^v?(\d+(?:\.\d+)+)~', 'Caddy'],
		'postgresql' => ['~\(PostgreSQL\)\s+(\d+(?:\.\d+)*)~', 'PostgreSQL'],
	];

	/**
	 * Where a system keeps the machine's id, in the order they are read: systemd's, then the one
	 * D-Bus keeps on a system without systemd.
	 */
	public const array MACHINE_ID_FILES = ['/etc/machine-id', '/var/lib/dbus/machine-id'];

	/**
	 * @param null|string $system the system's name and release, from `/etc/os-release`
	 * @param null|int    $cpus   the processors it has
	 * @param null|int    $memory its memory, in bytes
	 * @param null|string $php    the version of its `php`, none installed when null
	 * @param null|string $node   the version of its `node`, without the `v`, none installed when null
	 * @param array<string, string> $versions each web server and database installed, by its name in
	 *                                        {@see self::VERSION_COMMANDS}, as its product and its
	 *                                        version: `MariaDB 10.11.6`, `nginx 1.26.3`
	 * @param null|string $machine_id the machine's id, 32 hexadecimal digits, from
	 *                                {@see self::MACHINE_ID_FILES}
	 */
	public function __construct(
		public ?string $system,
		public ?int $cpus,
		public ?int $memory,
		public ?string $php,
		public ?string $node,
		public array $versions = [],
		public ?string $machine_id = null,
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
			self::versions($host),
			self::machineIdOf($host),
		);
	}

	/**
	 * The facts as `oz server status --json` answers them.
	 *
	 * @return array{
	 *     system: null|string,
	 *     cpus: null|int,
	 *     memory: null|int,
	 *     php: null|string,
	 *     node: null|string,
	 *     versions: array<string, string>,
	 *     machine_id: null|string
	 * }
	 */
	public function toArray(): array
	{
		return [
			'system'   => $this->system,
			'cpus'     => $this->cpus,
			'memory'   => $this->memory,
			'php'      => $this->php,
			'node'     => $this->node,
			'versions'   => $this->versions,
			'machine_id' => $this->machine_id,
		];
	}

	/**
	 * The product and version a web server or a database says it is, from what its command of
	 * {@see self::VERSION_COMMANDS} printed; null where that is not one. MySQL's name is asked of a
	 * MariaDB too, which a distribution installs in its place, so its own name is kept.
	 */
	public static function version(string $name, string $printed): ?string
	{
		if ('mysql' === $name) {
			return self::mysql($printed);
		}

		[$pattern, $product] = self::VERSION_PATTERNS[$name] ?? [null, null];

		if (null === $pattern || !\preg_match($pattern, \trim($printed), $m)) {
			return null;
		}

		return $product . ' ' . $m[1];
	}

	/**
	 * Each web server and database installed on a host, as {@see self::version()} writes it.
	 *
	 * @return array<string, string>
	 */
	private static function versions(HostInterface $host): array
	{
		$versions = [];

		foreach (self::VERSION_COMMANDS as $name => $command) {
			// Grouped, so a redirection of its own (nginx writes its version on stderr) comes first.
			$printed = self::output($host, '{ PATH="$PATH:/usr/sbin:/sbin"; ' . $command . '; }');
			$version = null === $printed ? null : self::version($name, $printed);

			if (null !== $version) {
				$versions[$name] = $version;
			}
		}

		return $versions;
	}

	/**
	 * A MariaDB writes its version with its name (`Ver 15.1 Distrib 10.11.6-MariaDB`, or
	 * `Ver 11.4.5-MariaDB` since 11); a MySQL writes it alone (`Ver 8.4.3`).
	 */
	private static function mysql(string $printed): ?string
	{
		if (\preg_match('~(\d+(?:\.\d+)+)-MariaDB~', $printed, $m)) {
			return 'MariaDB ' . $m[1];
		}

		return \preg_match('~Ver\s+(\d+(?:\.\d+)+)~', $printed, $m) ? 'MySQL ' . $m[1] : null;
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
	 * A machine's id as one of {@see self::MACHINE_ID_FILES} holds it: 32 hexadecimal digits on one
	 * line, written in lowercase. Null for anything else, an empty file included: a container image
	 * often ships one empty, to be filled at the first boot it never has.
	 */
	public static function machineId(string $content): ?string
	{
		$id = \strtolower(\trim($content));

		return \preg_match('~^[0-9a-f]{32}$~', $id) ? $id : null;
	}

	/**
	 * The memory in bytes from a `/proc/meminfo` file, which counts it in kibibytes.
	 */
	public static function memory(string $meminfo): ?int
	{
		return \preg_match('~^MemTotal:\s+(\d+)\s*kB~m', $meminfo, $m) ? (int) $m[1] * 1024 : null;
	}

	/**
	 * The first machine's id a host keeps, in the order of {@see self::MACHINE_ID_FILES}.
	 */
	public static function machineIdOf(HostInterface $host): ?string
	{
		foreach (self::MACHINE_ID_FILES as $file) {
			$id = self::machineId((string) $host->readFile($file));

			if (null !== $id) {
				return $id;
			}
		}

		return null;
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
