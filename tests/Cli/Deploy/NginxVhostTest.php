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
use OZONE\Core\Cli\Deploy\DeployInitializer;
use OZONE\Core\Http\HTTPEnvironment;
use OZONE\Core\Http\Uri;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The vhost `oz deploy init` writes for a host serving two scopes, one at its root and one at
 * `/api`, read by a real nginx and served to a real PHP-FPM (`nginx/`, Debian's own packages).
 *
 * The entry points there are stubs that report what PHP received; what OZone makes of it is asked
 * of OZone itself, here, through `Uri::createFromEnvironment()`, so the test covers the whole way
 * from a request's path to the path a route reads.
 *
 * Runs on the host, which drives Docker (`make test-nginx`).
 *
 * @internal
 */
#[CoversClass(DeployInitializer::class)]
#[Group('nginx')]
final class NginxVhostTest extends TestCase
{
	private const string IMAGE = 'ozone-test-nginx';

	private const string HOST = 'shared.test';

	private static ?string $container = null;

	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		if (0 !== self::docker(['info'])['code']) {
			if (\getenv('OZ_TEST_NGINX_REQUIRED')) {
				self::fail('Docker is unavailable (OZ_TEST_NGINX_REQUIRED is set).');
			}

			self::markTestSkipped('Docker is unavailable: no nginx to read the vhost.');
		}

		$build = self::docker(['build', '-q', '-t', self::IMAGE, __DIR__ . '/nginx']);

		self::assertSame(0, $build['code'], 'The nginx image did not build: ' . $build['output']);

		$vhost = DeployInitializer::sharedVhost(self::HOST, 'test', '8M', [
			['scope' => 'www', 'path' => '', 'document_root' => '/srv/app/public/www', 'pool' => 'test-www'],
			['scope' => 'api', 'path' => '/api', 'document_root' => '/srv/app/public/api', 'pool' => 'test-api'],
		]);
		$file  = (string) \tempnam(\sys_get_temp_dir(), 'oz-vhost-');

		\file_put_contents($file, $vhost);

		$name = 'ozone-test-nginx-' . \getmypid();

		self::docker(['rm', '-f', $name]);
		self::assertSame(0, self::docker(['create', '--name', $name, self::IMAGE])['code']);

		self::$container = $name;

		// Copied rather than mounted: a bind mount from the host's temporary directory is not what
		// every Docker sees.
		self::assertSame(0, self::docker(['cp', $file, $name . ':/etc/nginx/conf.d/shared.conf'])['code']);
		\unlink($file);
		self::assertSame(0, self::docker(['start', $name])['code']);

		for ($i = 0; $i < 50; ++$i) {
			if ('200' === self::get('/')['status']) {
				return;
			}

			\usleep(200_000);
		}

		self::fail('nginx did not answer: ' . self::docker(['logs', $name])['output']);
	}

	#[Override]
	public static function tearDownAfterClass(): void
	{
		if (null !== self::$container) {
			self::docker(['rm', '-f', self::$container]);
			self::$container = null;
		}

		parent::tearDownAfterClass();
	}

	public function testNginxAcceptsTheVhost(): void
	{
		$test = self::exec(['nginx', '-t']);

		self::assertSame(0, $test['code'], $test['output']);
	}

	public function testAScopeBelowTheRootGetsItsEntryAndOZoneReadsItsPath(): void
	{
		$answer = self::get('/api/events/1?page=2');

		self::assertSame('200', $answer['status']);

		$received = self::json($answer['body']);

		self::assertSame('/srv/app/public/api/index.php', $received['file']);
		self::assertSame('/api/index.php', $received['SCRIPT_NAME']);

		$uri = Uri::createFromEnvironment(HTTPEnvironment::mock($received));

		self::assertSame('/api', $uri->getBasePath());
		self::assertSame('/events/1', '/' . \ltrim($uri->getPath(), '/'));
	}

	public function testTheScopeAtTheRootGetsItsEntryWithNoBasePath(): void
	{
		$received = self::json(self::get('/pages/1')['body']);

		self::assertSame('/srv/app/public/www/index.php', $received['file']);

		$uri = Uri::createFromEnvironment(HTTPEnvironment::mock($received));

		self::assertSame('', $uri->getBasePath());
		self::assertSame('/pages/1', '/' . \ltrim($uri->getPath(), '/'));
	}

	public function testTheScopesPathWithoutItsSlashIsRedirected(): void
	{
		$answer = self::get('/api');

		self::assertSame('301', $answer['status']);
		self::assertStringEndsWith('/api/', $answer['location']);
	}

	public function testEachScopesPublicFilesAreServedThroughItsLink(): void
	{
		self::assertSame('api-static', \trim(self::get('/api/static/hello.txt')['body']));
		self::assertSame('www-static', \trim(self::get('/static/hello.txt')['body']));
	}

	public function testRobotsTxtIsTheRootScopesRoute(): void
	{
		self::assertSame('/srv/app/public/www/index.php', self::json(self::get('/robots.txt')['body'])['file']);
	}

	public function testADotfileIsRefusedUnderEveryPath(): void
	{
		self::assertSame('403', self::get('/api/.env')['status']);
		self::assertSame('403', self::get('/.env')['status']);
	}

	/**
	 * A request to the vhost from inside the container.
	 *
	 * @return array{status: string, location: string, body: string}
	 */
	private static function get(string $path): array
	{
		$result = self::exec([
			'curl',
			'-s',
			'-H',
			'Host: ' . self::HOST,
			'-w',
			"\n%{http_code} %{redirect_url}",
			'http://127.0.0.1' . $path,
		]);
		$cut    = \strrpos($result['output'], "\n");
		$tail   = \explode(' ', \trim(false === $cut ? '' : \substr($result['output'], $cut + 1)), 2);

		return [
			'status'   => $tail[0],
			'location' => $tail[1] ?? '',
			'body'     => false === $cut ? $result['output'] : \substr($result['output'], 0, $cut),
		];
	}

	/**
	 * @return array<string, string>
	 */
	private static function json(string $body): array
	{
		$decoded = \json_decode($body, true);

		self::assertIsArray($decoded, 'Not what an entry point answers: ' . $body);

		return \array_map('strval', $decoded);
	}

	/**
	 * @param list<string> $command
	 *
	 * @return array{code: int, output: string}
	 */
	private static function exec(array $command): array
	{
		return self::docker(['exec', (string) self::$container, ...$command]);
	}

	/**
	 * @param list<string> $args
	 *
	 * @return array{code: int, output: string}
	 */
	private static function docker(array $args): array
	{
		$process = new Process(['docker', ...$args], null, null, null, 900.0);
		$process->run();

		return [
			'code'   => (int) $process->getExitCode(),
			'output' => $process->getOutput() . $process->getErrorOutput(),
		];
	}
}
