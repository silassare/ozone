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

namespace OZONE\Tests\Cli\Deploy;

use Override;
use OZONE\Core\Cli\Deploy\DistArchive;
use OZONE\Core\Exceptions\RuntimeException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A prebuilt tree, packed by the system's own `tar` and listed back by it: what a release must
 * never carry -- the repository, and the project's state and secrets -- is left out, and nothing
 * else is.
 *
 * @internal
 */
#[CoversClass(DistArchive::class)]
final class DistArchiveTest extends TestCase
{
	/** The files of the tree packed. */
	private const array TREE = [
		'.git/HEAD',
		'oweb.json',
		'front/apps/web/dist/index.js',
		'backend/.env',
		'backend/data/root/state.json',
		'backend/.ozone/build/x.php',
		'backend/app/boot.php',
		'backend/vendor/autoload.php',
		'backend/sub/.env',
	];

	private string $dir = '';

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		$this->dir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'oz_dist_' . \bin2hex(\random_bytes(6));

		foreach (self::TREE as $file) {
			$path = $this->dir . '/' . $file;

			@\mkdir(\dirname($path), 0o775, true);
			\file_put_contents($path, $file);
		}
	}

	#[Override]
	protected function tearDown(): void
	{
		new Process(['rm', '-rf', $this->dir])->run();

		parent::tearDown();
	}

	public function testTheProjectsStateAndSecretsAndTheRepositoryAreLeftOut(): void
	{
		self::assertSame(
			['backend/app', 'backend/sub', 'backend/vendor', 'front', 'oweb.json'],
			DistArchive::members($this->dir, 'backend')
		);

		// At the root, what is left out is the root's own.
		self::assertSame(['backend', 'front', 'oweb.json'], DistArchive::members($this->dir));
	}

	public function testTheArchiveHoldsTheTreeAsTarListsIt(): void
	{
		$file = DistArchive::pack($this->dir, 'backend');

		try {
			$list = new Process(['tar', '-tzf', $file]);
			$list->mustRun();

			$files = \array_values(\array_filter(
				\explode("\n", $list->getOutput()),
				static fn (string $line): bool => '' !== $line && !\str_ends_with($line, '/')
			));

			\sort($files);

			self::assertSame([
				'backend/app/boot.php',
				'backend/sub/.env',
				'backend/vendor/autoload.php',
				'front/apps/web/dist/index.js',
				'oweb.json',
			], $files);
		} finally {
			\unlink($file);
		}
	}

	public function testAProjectNotInTheTreeIsRefused(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('~is not in the tree to deploy~');

		DistArchive::members($this->dir, 'api');
	}
}
