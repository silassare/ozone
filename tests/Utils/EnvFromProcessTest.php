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

namespace OZONE\Tests\Utils;

use Override;
use OZONE\Core\Utils\Env;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class EnvFromProcessTest.
 *
 * A project's env file is its environment, and the process's own variables override it only when
 * the project opts in: a container configured by its environment does, a developer's shell never
 * does silently.
 *
 * @internal
 */
#[CoversClass(Env::class)]
final class EnvFromProcessTest extends TestCase
{
	private const string NAME = 'OZ_TEST_ENV_FROM_PROCESS_PROBE';

	private string $dir;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		$this->dir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'oz_env_process_' . \bin2hex(\random_bytes(6));

		\mkdir($this->dir, 0o775, true);
		\putenv(self::NAME . '=from-process');
		\putenv('OZ_TEST_ENV_PORT_PROBE=3307');
	}

	#[Override]
	protected function tearDown(): void
	{
		\putenv(self::NAME);
		\putenv('OZ_TEST_ENV_PORT_PROBE');
		\putenv(Env::FROM_PROCESS);
		\exec(\sprintf('rm -rf %s', \escapeshellarg($this->dir)));

		parent::tearDown();
	}

	public function testTheFileAloneByDefault(): void
	{
		$env = new Env($this->file(self::NAME . "=from-file\n"));

		self::assertSame('from-file', $env->get(self::NAME));
		self::assertNull($env->get('OZ_TEST_ENV_PORT_PROBE'), 'a variable the file does not hold is not read');
	}

	public function testTheProcessOverridesTheFileWhenTheFileOptsIn(): void
	{
		$env = new Env($this->file(self::NAME . "=from-file\nOZ_ENV_FROM_PROCESS=true\nOZ_TEST_KEPT=kept\n"));

		self::assertSame('from-process', $env->get(self::NAME));
		self::assertSame(3307, $env->get('OZ_TEST_ENV_PORT_PROBE'), 'read as a file would read it');
		self::assertSame('kept', $env->get('OZ_TEST_KEPT'), 'the file is the default');
	}

	public function testTheProcessOverridesTheFileWhenTheProcessOptsIn(): void
	{
		$path   = $this->file(self::NAME . "=from-file\n");
		$before = new Env($path)->getSignature();

		\putenv(Env::FROM_PROCESS . '=1');

		$env = new Env($path);

		self::assertSame('from-process', $env->get(self::NAME));
		self::assertNotSame($before, $env->getSignature(), 'what a cache is keyed by changes with it');

		\putenv(self::NAME . '=changed');

		self::assertNotSame($env->getSignature(), new Env($path)->getSignature());
	}

	private function file(string $content): string
	{
		$path = $this->dir . \DIRECTORY_SEPARATOR . '.env';

		\file_put_contents($path, $content);

		return $path;
	}
}
