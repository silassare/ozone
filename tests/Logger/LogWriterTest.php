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

namespace OZONE\Tests\Logger;

use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Logger\LogWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Class LogWriterTest.
 *
 * @internal
 */
#[CoversClass(LogWriter::class)]
final class LogWriterTest extends TestCase
{
	public function testLogsUnderTheProjectLogsDir(): void
	{
		$writer = new class extends LogWriter {
			public function file(): string
			{
				return $this->log_file;
			}
		};

		self::assertStringStartsWith(app()->getProjectDir()->getRoot(), $writer->file());
		self::assertStringEndsWith(
			DS . '.ozone' . DS . 'logs' . DS . 'ozone.' . OZ_SCOPE_NAME . '.log',
			$writer->file()
		);
	}

	public function testFullFileIsRotatedNotTruncated(): void
	{
		$dir  = \sys_get_temp_dir() . DS . 'oz-log-writer-test-' . \bin2hex(\random_bytes(4));
		$file = $dir . DS . 'app.log';
		\mkdir($dir);

		try {
			$writer = new LogWriter($file, 10, 2);

			foreach (['first', 'second', 'third', 'fourth'] as $message) {
				$writer->write('info', $message);
			}

			self::assertStringContainsString('fourth', (string) \file_get_contents($file));
			self::assertStringContainsString('third', (string) \file_get_contents($dir . DS . 'app.1.log'));
			self::assertStringContainsString('second', (string) \file_get_contents($dir . DS . 'app.2.log'));
			// Beyond max_files: dropped.
			self::assertFileDoesNotExist($dir . DS . 'app.3.log');
		} finally {
			\array_map('unlink', (array) \glob($dir . DS . '*'));
			\rmdir($dir);
		}
	}

	public function testAnExceptionInTheContextIsWrittenAsItsTextNotItsArguments(): void
	{
		$dir  = \sys_get_temp_dir() . DS . 'oz-log-writer-test-' . \bin2hex(\random_bytes(4));
		$file = $dir . DS . 'app.log';
		\mkdir($dir);

		// An argument that holds itself, as a request holds its app and the app its request.
		$circular       = new stdClass();
		$circular->self = $circular;
		$circular->rows = \array_fill(0, 2000, \str_repeat('x', 100));

		// The argument is what the trace holds: given, and marked as reached.
		$thrower = static function (stdClass $holder): never {
			$holder->reached = true;

			throw new RuntimeException('The prerendered pages are missing.');
		};

		try {
			$thrower($circular);
		} catch (RuntimeException $e) {
			$caught = $e;
		}

		$warnings = [];
		\set_error_handler(static function (int $code, string $message) use (&$warnings): bool {
			$warnings[] = $message;

			return true;
		});

		try {
			$writer = new LogWriter($file, 10_000_000, 1);
			$writer->write('warning', 'A page could not be drawn.', [
				'exception' => $caught,
				'scope'     => 'web',
				'ok'        => false,
			]);

			$written = (string) \file_get_contents($file);

			self::assertSame([], $warnings);
			self::assertStringContainsString('The prerendered pages are missing.', $written);
			self::assertStringContainsString('scope => web', $written);
			self::assertStringContainsString('ok => false', $written);
			// The trace names where, never what the calls were given.
			self::assertStringNotContainsString(\str_repeat('x', 100), $written);
			self::assertLessThan(200, \substr_count($written, "\n"));
		} finally {
			\restore_error_handler();
			\array_map('unlink', (array) \glob($dir . DS . '*'));
			\rmdir($dir);
		}
	}
}
