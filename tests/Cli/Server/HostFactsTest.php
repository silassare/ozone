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

namespace OZONE\Tests\Cli\Server;

use OZONE\Core\Cli\Server\HostFacts;
use OZONE\Core\Cli\Server\LocalHost;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(HostFacts::class)]
final class HostFactsTest extends TestCase
{
	public function testTheSystemIsItsPrettyNameElseItsNameAndVersion(): void
	{
		self::assertSame('Debian GNU/Linux 13 (trixie)', HostFacts::system(
			"PRETTY_NAME=\"Debian GNU/Linux 13 (trixie)\"\nNAME=\"Debian GNU/Linux\"\nVERSION_ID=\"13\"\n"
		));
		self::assertSame('Alpine Linux 3.22.1', HostFacts::system("NAME=\"Alpine Linux\"\nVERSION_ID=3.22.1\n"));
		self::assertNull(HostFacts::system(''));
	}

	public function testTheMemoryIsReadInBytes(): void
	{
		self::assertSame(4_026_531_840, HostFacts::memory("MemTotal:        3932160 kB\nMemFree:  1000 kB\n"));
		self::assertNull(HostFacts::memory('nothing here'));
	}

	public function testTheMachineIdIsThirtyTwoHexadecimalDigits(): void
	{
		self::assertSame('0123456789abcdef0123456789abcdef', HostFacts::machineId("0123456789ABCDEF0123456789abcdef\n"));
		self::assertNull(HostFacts::machineId(''), 'a container image ships it empty');
		self::assertNull(HostFacts::machineId("uninitialized\n"), 'systemd writes this before the first boot');
		self::assertNull(HostFacts::machineId('0123456789abcdef'));
	}

	#[DataProvider('provideAVersionIsReadAsItsProgramPrintsItCases')]
	public function testAVersionIsReadAsItsProgramPrintsIt(string $name, string $printed, ?string $expected): void
	{
		self::assertSame($expected, HostFacts::version($name, $printed));
	}

	public static function provideAVersionIsReadAsItsProgramPrintsItCases(): iterable
	{
		yield 'nginx' => ['nginx', 'nginx version: nginx/1.26.3', 'nginx 1.26.3'];

		yield 'apache' => [
			'apache',
			"Server version: Apache/2.4.65 (Debian)\nServer built:   2025-07-29",
			'Apache 2.4.65',
		];

		yield 'caddy' => ['caddy', 'v2.6.2 h1:P0B7ksUJRDl/6YEbs2fQjf6yKrSx/n5dSqGUa5EXMoo=', 'Caddy 2.6.2'];

		yield 'a MariaDB, as 10 wrote it' => [
			'mysql',
			'/usr/sbin/mysqld  Ver 15.1 Distrib 10.11.6-MariaDB, for debian-linux-gnu (x86_64)',
			'MariaDB 10.11.6',
		];

		yield 'a MariaDB, as 11 writes it' => [
			'mysql',
			'mariadbd  Ver 11.8.3-MariaDB-0+deb13u1 from Debian for debian-linux-gnu on x86_64',
			'MariaDB 11.8.3',
		];

		yield 'a MySQL' => [
			'mysql',
			'/usr/sbin/mysqld  Ver 8.4.3 for Linux on x86_64 (MySQL Community Server - GPL)',
			'MySQL 8.4.3',
		];

		yield 'PostgreSQL' => ['postgresql', 'postgres (PostgreSQL) 17.6 (Debian 17.6-0+deb13u1)', 'PostgreSQL 17.6'];

		yield 'what is not a version' => ['nginx', 'sh: nginx: not found', null];

		yield 'a name no provision gives' => ['redis', 'Redis server v=7.0.15', null];
	}

	public function testThisMachinesFactsAreItsOwn(): void
	{
		$facts = HostFacts::of(new LocalHost());

		self::assertSame(\PHP_VERSION, $facts->php);
		self::assertGreaterThan(0, (int) $facts->cpus);
		self::assertSame(
			['system', 'cpus', 'memory', 'php', 'node', 'versions', 'machine_id'],
			\array_keys($facts->toArray())
		);

		$kept = null;

		foreach (HostFacts::MACHINE_ID_FILES as $file) {
			$kept ??= \is_readable($file) ? HostFacts::machineId((string) \file_get_contents($file)) : null;
		}

		self::assertSame($kept, $facts->machine_id);
	}
}
