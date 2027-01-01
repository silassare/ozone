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

namespace OZONE\Tests\Integration\Http;

use OZONE\Core\Testing\DbTestConfig;
use OZONE\Core\Testing\OZTestProject;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Class HeadRequestTest.
 *
 * HEAD requests over HTTP to a route whose GET uses something up.
 *
 * @internal
 */
#[CoversNothing]
final class HeadRequestTest extends TestCase
{
	/**
	 * A link to a private file is used by the request that reads the file: a HEAD, as a link checker
	 * sends, says what is there and leaves it to the person it was sent to. Its secret is checked.
	 */
	#[DataProvider('provideAHeadRequestLeavesASharedFileLinkUsableCases')]
	public function testAHeadRequestLeavesASharedFileLinkUsable(DbTestConfig $config): void
	{
		$proj = OZTestProject::create('head-' . $config->rdbms, fresh: true);

		$proj->useDatabase($config);
		$proj->oz('db', 'build', '--build-all', '--class-only')->mustRun();
		$proj->cleanDb();
		$proj->oz('migrations', 'create', '--force', '--label=initial')->mustRun();
		$proj->oz('migrations', 'run', '--skip-backup')->mustRun();
		$proj->writeFileFromStub('SharedFile', 'shared_file.php', []);

		$path = \trim(new Process(['php', 'shared_file.php'], $proj->getPath())->mustRun()->getOutput());

		[$server, $host, $port] = $proj->startServer();

		try {
			$url = "http://{$host}:{$port}{$path}";

			[$status, $headers, $body] = self::send('HEAD', $url);

			self::assertSame([200, ''], [$status, $body]);
			self::assertContains('Content-Length: 11', $headers);
			self::assertSame(200, self::send('HEAD', $url)[0]);

			// Without the right secret, nothing is said of the file.
			$forged = (string) \preg_replace_callback(
				'~[a-z0-9]{32,}~',
				static fn (array $m): string => \strrev($m[0]),
				$url
			);

			self::assertContains(self::send('HEAD', $forged)[0], [401, 403, 404]);

			[$status, , $body] = self::send('GET', $url);

			self::assertSame([200, 'shared once'], [$status, $body]);

			// Used: neither method reads it again.
			self::assertSame(401, self::send('GET', $url)[0]);
			self::assertSame(401, self::send('HEAD', $url)[0]);
		} finally {
			$server->stop(3);
			$proj->destroy();
		}
	}

	/**
	 * @return iterable<string, array{DbTestConfig}>
	 */
	public static function provideAHeadRequestLeavesASharedFileLinkUsableCases(): iterable
	{
		return DbTestConfig::allConfigured('head');
	}

	/**
	 * @return array{0: int, 1: list<string>, 2: string} the status, the header lines and the body
	 */
	private static function send(string $method, string $url): array
	{
		$body = (string) \file_get_contents($url, false, \stream_context_create(['http' => [
			'method'        => $method,
			'ignore_errors' => true,
			'header'        => "Accept: application/json\r\n",
			'timeout'       => 30,
		]]));

		$headers = \http_get_last_response_headers() ?? [];

		\preg_match('~^HTTP/\S+\s+(\d{3})~', $headers[0] ?? '', $m);

		return [(int) ($m[1] ?? 0), $headers, $body];
	}
}
