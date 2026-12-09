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

	public function testThisMachinesFactsAreItsOwn(): void
	{
		$facts = HostFacts::of(new LocalHost());

		self::assertSame(\PHP_VERSION, $facts->php);
		self::assertGreaterThan(0, (int) $facts->cpus);
		self::assertSame(
			['system', 'cpus', 'memory', 'php', 'node'],
			\array_keys($facts->toArray())
		);
	}
}
