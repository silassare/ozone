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

namespace OZONE\Tests\Integration\Project;

use Override;
use OZONE\Core\Testing\OZTestProject;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * One built-in server for every scope (`oz project serve --all`): each request goes to the scope
 * whose origin host and path it is under, with the base path a web server mounting the scope there
 * reports, and a scope's own files are served from its public directory.
 *
 * The project: `www` at the root of `site.localhost`, `docs` at `/guide` of it -- a path that is not
 * its directory's name, which PHP's server alone would never find -- and the API at its own origin.
 *
 * @internal
 */
#[CoversNothing]
final class ProjectServeAllTest extends TestCase
{
	private const string SITE = 'site.localhost';

	private static OZTestProject $proj;
	private static ?Process $server = null;
	private static int $port        = 0;

	/** @var list<array{scope: string, host: null|string, path: string, root: string}> */
	private static array $routes = [];

	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		$proj = OZTestProject::create('project-serve-all', fresh: true);

		$proj->writeEnv([
			'OZ_DB_RDBMS' => 'sqlite',
			'OZ_DB_HOST'  => $proj->getPath() . '/serve_all.sqlite',
		]);
		$proj->oz('scopes', 'add', '--name=www', '--origin=http://' . self::SITE, '--api=false')->mustRun();
		$proj->oz(
			'scopes',
			'add',
			'--name=docs',
			'--origin=http://' . self::SITE,
			'--path=/guide',
			'--api=false'
		)->mustRun();
		$proj->writeFile('public/www/hello.txt', 'from www');
		$proj->writeFile('public/docs/hello.txt', 'from docs');

		self::$proj = $proj;

		[self::$server, , self::$port] = $proj->startServer(all: true);

		$table        = \json_decode(
			(string) \file_get_contents($proj->getPath() . '/.ozone/cache/root/server.routes.json'),
			true
		);
		self::$routes = $table['routes'];
	}

	#[Override]
	public static function tearDownAfterClass(): void
	{
		if (null !== self::$server && self::$server->isRunning()) {
			self::$server->stop(0);
		}

		self::$proj->destroy();

		parent::tearDownAfterClass();
	}

	public function testEachScopeIsRoutedAtItsOriginsHostAndItsPath(): void
	{
		$routes = [];

		foreach (self::$routes as $route) {
			$routes[$route['scope']] = [$route['host'], $route['path']];
		}

		self::assertSame([self::SITE, ''], $routes['www']);
		self::assertSame([self::SITE, '/guide'], $routes['docs']);
		self::assertArrayHasKey('api', $routes);
	}

	public function testAScopesFileIsServedFromItsOwnPublicDirectory(): void
	{
		self::assertSame([200, 'from www'], self::get(self::SITE, '/hello.txt'));
		self::assertSame([200, 'from docs'], self::get(self::SITE, '/guide/hello.txt'));
	}

	/**
	 * `/guide/robots.txt` is OZone's route of the `docs` scope: it answers only where the request's
	 * base path is `/guide`, read off `SCRIPT_NAME`, and the rest is `robots.txt`.
	 */
	public function testAScopeAtAPathReadsItsBasePath(): void
	{
		[$status, $body] = self::get(self::SITE, '/guide/robots.txt');

		self::assertSame(200, $status, $body);
		self::assertStringContainsString('User-agent', $body);
	}

	public function testTheApiAnswersAtItsOwnHost(): void
	{
		$api = \array_values(\array_filter(self::$routes, static fn (array $one): bool => 'api' === $one['scope']))[0];

		[, $body] = self::get((string) $api['host'], $api['path'] . '/nonexistent-route-xyz');
		$data     = \json_decode($body, true);

		self::assertIsArray($data, $body);
		self::assertSame(1, $data['error']);
	}

	public function testAHostNoScopeHasIsRefusedNamingTheOnesItAnswers(): void
	{
		[$status, $body] = self::get('nobody.localhost', '/');

		self::assertSame(404, $status);
		self::assertStringContainsString('No scope of this server answers nobody.localhost/', $body);
		self::assertStringContainsString(self::SITE . '/guide/ (docs)', $body);
	}

	public function testAFileOutsideTheScopesDirectoryIsNeverServed(): void
	{
		[, $body] = self::get(self::SITE, '/..%2F..%2Fcomposer.json');

		self::assertStringNotContainsString('"require"', $body);
	}

	/**
	 * A GET through the server, as a browser at that host asks it.
	 *
	 * @return array{0: int, 1: string}
	 */
	private static function get(string $host, string $path): array
	{
		$socket = \fsockopen('127.0.0.1', self::$port, $errno, $errstr, 5);

		self::assertIsResource($socket, $errstr);

		\fwrite($socket, "GET {$path} HTTP/1.0\r\nHost: {$host}\r\nAccept: application/json\r\n\r\n");

		$raw = (string) \stream_get_contents($socket);

		\fclose($socket);

		[$head, $body] = \explode("\r\n\r\n", $raw, 2) + ['', ''];

		return [(int) (\explode(' ', $head)[1] ?? 0), $body];
	}
}
