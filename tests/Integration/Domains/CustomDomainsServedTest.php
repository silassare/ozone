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

namespace OZONE\Tests\Integration\Domains;

use Override;
use OZONE\Core\Testing\OZTestProject;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Attached domains on a served project: attached and detached from the command line, their token
 * answered at `/.well-known/oz-domain` for their own host only, a request to one served by the
 * routes of the pattern it is attached to with the pattern's part set, and a domain that leads
 * nowhere said to reach nothing.
 *
 * `.invalid` never resolves (RFC 6761), which is what makes the reach check's answer certain here.
 *
 * @internal
 */
#[CoversNothing]
final class CustomDomainsServedTest extends TestCase
{
	private const string HOST    = '127.0.0.1';
	private const string DOMAIN  = 'shop.sika.invalid';
	private const string PATTERN = '{store}.example.com';

	private static ?OZTestProject $proj = null;

	/** @var null|array{0: Process, 1: string, 2: int} */
	private static ?array $server = null;

	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		$proj = OZTestProject::create('custom-domains', fresh: true);
		$path = $proj->getPath();

		$proj->writeEnv([
			'OZ_DB_RDBMS' => 'sqlite',
			'OZ_DB_HOST'  => $path . '/custom_domains.sqlite',
		]);

		$proj->writeFile('app/StoreRoutes.php', \sprintf(<<<'PHP'
			<?php

			declare(strict_types=1);

			namespace %s;

			use OZONE\Core\Http\Body;
			use OZONE\Core\Http\Response;
			use OZONE\Core\Router\Interfaces\RouteProviderInterface;
			use OZONE\Core\Router\RouteInfo;
			use OZONE\Core\Router\Router;

			final class StoreRoutes implements RouteProviderInterface
			{
				public static function routesVersion(): ?string
				{
					return null;
				}

				public static function registerRoutes(Router $router): void
				{
					$router->get('/store-page', static function (RouteInfo $ri): Response {
						$context = $ri->getContext();

						return $context->getResponse()->withBody(Body::fromString(
							$ri->param('store') . '|' . $context->buildRouteUri('test:store.page')
						));
					})->host('%s')->name('test:store.page');
				}
			}
			PHP, $proj->getNamespace(), self::PATTERN));

		$proj->setSetting('oz.routes', $proj->getNamespace() . '\StoreRoutes', true);
		$proj->setSetting('oz.domains', 'OZ_CUSTOM_DOMAINS_ENABLED', true);

		$proj->oz('db', 'build', '--build-all', '--class-only')->mustRun();
		$proj->oz('migrations', 'create', '--force', '--label=initial')->mustRun();
		$proj->oz('migrations', 'run', '--skip-backup')->mustRun();

		self::$proj = $proj;

		try {
			self::$server = $proj->startServer('api', self::HOST);
		} catch (RuntimeException $e) {
			$proj->destroy();
			self::$proj = null;
			self::fail($e->getMessage());
		}
	}

	#[Override]
	public static function tearDownAfterClass(): void
	{
		if (self::$server && self::$server[0]->isRunning()) {
			self::$server[0]->stop(3);
		}

		self::$proj?->destroy();

		self::$server = null;
		self::$proj   = null;

		parent::tearDownAfterClass();
	}

	public function testADomainIsServedAsItsPatternAndAnswersItsTokenUntilDetached(): void
	{
		$attached = self::json(
			'domains',
			'attach',
			'--domain=' . \strtoupper(self::DOMAIN),
			'--scope=api',
			'--pattern=' . self::PATTERN,
			'--params=store=sika',
			'--by-name=Eli Mensah',
			'--json'
		);

		self::assertSame(self::DOMAIN, $attached['host']);
		self::assertSame('sika.example.com', $attached['served_as']);
		self::assertSame(['store' => 'sika'], $attached['params']);
		self::assertSame('operator', $attached['attached']['as']);
		self::assertSame('Eli Mensah', $attached['attached']['by_name']);
		self::assertSame('checking', $attached['reach']['state']);
		self::assertSame('server', $attached['cert']['holder']);
		self::assertSame('waiting', $attached['cert']['state']);
		self::assertFalse($attached['cert']['given']);

		// The token of the domain, for the domain only.
		$token = self::get('/.well-known/oz-domain', self::DOMAIN);

		self::assertSame(200, $token['status'], $token['body']);
		self::assertMatchesRegularExpression('~^[a-f0-9]{64}$~D', $token['body']);
		self::assertSame(404, self::get('/.well-known/oz-domain', 'other.sika.invalid')['status']);
		self::assertSame(404, self::get('/.well-known/oz-domain', 'sika.example.com')['status']);

		// Served by the pattern's route, its part set, and a link to the same page stays on the domain.
		$page = self::get('/store-page', self::DOMAIN);

		self::assertSame(200, $page['status'], $page['body']);
		self::assertStringStartsWith('sika|', $page['body']);
		self::assertStringContainsString('//' . self::DOMAIN, $page['body']);
		self::assertStringNotContainsString('example.com', $page['body']);

		// The route of the pattern stays its own: an unattached host matches nothing.
		self::assertSame(404, self::get('/store-page', 'other.sika.invalid')['status']);

		// Asked, it reaches nothing: the name does not resolve.
		$checked = self::json('domains', 'check', '--domain=' . self::DOMAIN, '--json');

		self::assertSame('unreachable', $checked['reach']['state']);
		self::assertSame('OZ_DOMAIN_REACH_NO_ANSWER', $checked['reach']['why']['key']);
		self::assertIsInt($checked['reach']['checked_at']);
		self::assertSame('waiting', $checked['cert']['state']);

		$listed = self::json('domains', 'list', '--json');

		self::assertSame([self::DOMAIN], \array_column($listed['items'], 'host'));

		self::json('domains', 'detach', '--domain=' . self::DOMAIN, '--json');

		self::assertSame(404, self::get('/.well-known/oz-domain', self::DOMAIN)['status']);
		self::assertSame(404, self::get('/store-page', self::DOMAIN)['status']);
	}

	public function testThePatternMustBeGivenAValueForEachOfItsPartsAndNothingElse(): void
	{
		foreach (['--params=shop=sika', '--params=store=sika,city=cotonou', '--params=store=Sika.Evil'] as $params) {
			$run = self::proj()->oz(
				'domains',
				'attach',
				'--domain=other.sika.invalid',
				'--scope=api',
				'--pattern=' . self::PATTERN,
				$params,
				'--json'
			);
			$run->run();

			self::assertNotSame(0, $run->getExitCode(), $params . ': ' . $run->getOutput());
		}

		self::assertSame([], self::json('domains', 'list', '--json')['items']);
	}

	public function testTheApiIsForAdministratorsOnly(): void
	{
		[, $host, $port] = self::server();

		$ctx = \stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true]]);

		\file_get_contents("http://{$host}:{$port}/domains", false, $ctx);

		$status = 0;

		foreach (\http_get_last_response_headers() ?? [] as $line) {
			if (\preg_match('~^HTTP/\S+ (\d+)~', $line, $m)) {
				$status = (int) $m[1];
			}
		}

		self::assertContains($status, [401, 403]);
	}

	/**
	 * Runs a command with --json and answers its `data`.
	 *
	 * @return array<string, mixed>
	 */
	private static function json(string ...$args): array
	{
		$run = self::proj()->oz(...$args);
		$run->mustRun();

		$decoded = \json_decode($run->getOutput(), true, 512, \JSON_THROW_ON_ERROR);

		self::assertIsArray($decoded);
		self::assertIsArray($decoded['data'] ?? null, $run->getOutput());

		return $decoded['data'];
	}

	/**
	 * A GET to the served scope, as a request for a host.
	 *
	 * @return array{status: int, body: string}
	 */
	private static function get(string $path, string $host): array
	{
		[, $address, $port] = self::server();

		$ctx = \stream_context_create(['http' => [
			'timeout'         => 10,
			'ignore_errors'   => true,
			'follow_location' => 0,
			'header'          => 'Host: ' . $host . "\r\n",
		]]);

		$body   = (string) \file_get_contents("http://{$address}:{$port}{$path}", false, $ctx);
		$status = 0;

		foreach (\http_get_last_response_headers() ?? [] as $line) {
			if (\preg_match('~^HTTP/\S+ (\d+)~', $line, $m)) {
				$status = (int) $m[1];
			}
		}

		return ['status' => $status, 'body' => \trim($body)];
	}

	/**
	 * @return array{0: Process, 1: string, 2: int}
	 */
	private static function server(): array
	{
		return self::$server ?? throw new RuntimeException('The server did not start.');
	}

	private static function proj(): OZTestProject
	{
		return self::$proj ?? throw new RuntimeException('The project was not created.');
	}
}
