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

namespace OZONE\Tests\Http\Client;

use Override;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Http\Client\AddressGuard;
use OZONE\Core\Http\Client\HttpClient;
use OZONE\Core\Http\Client\HttpClientResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Class HttpClientTest.
 *
 * The address guard, by address, and the client against a real server on this machine.
 *
 * @internal
 */
#[CoversClass(AddressGuard::class)]
#[CoversClass(HttpClient::class)]
#[CoversClass(HttpClientResponse::class)]
final class HttpClientTest extends TestCase
{
	private static ?Process $server = null;

	private static int $port = 0;

	private static string $dir = '';

	#[Override]
	public static function tearDownAfterClass(): void
	{
		self::$server?->stop(1);
		self::$server = null;

		if ('' !== self::$dir) {
			@\unlink(self::$dir . '/router.php');
			@\rmdir(self::$dir);
		}

		parent::tearDownAfterClass();
	}

	#[DataProvider('provideAnAddressIsJudgedByWhatItLeadsToCases')]
	public function testAnAddressIsJudgedByWhatItLeadsTo(string $ip, ?string $refused_as): void
	{
		self::assertSame($refused_as, AddressGuard::refusedAs($ip));
	}

	/**
	 * @return iterable<string, array{string, null|string}>
	 */
	public static function provideAnAddressIsJudgedByWhatItLeadsToCases(): iterable
	{
		yield 'public v4' => ['93.184.216.34', null];

		yield 'public v6' => ['2606:2800:220:1:248:1893:25c8:1946', null];

		yield 'loopback v4' => ['127.0.0.1', 'loopback'];

		yield 'loopback v4, elsewhere in the range' => ['127.8.9.10', 'loopback'];

		yield 'loopback v6' => ['::1', 'loopback'];

		yield 'unspecified' => ['0.0.0.0', 'unspecified'];

		yield 'unspecified v6' => ['::', 'unspecified'];

		yield 'private 10' => ['10.1.2.3', 'private'];

		yield 'private 172.16' => ['172.31.255.255', 'private'];

		yield 'not private 172.32' => ['172.32.0.1', null];

		yield 'private 192.168' => ['192.168.1.1', 'private'];

		yield 'carrier-grade NAT' => ['100.64.0.1', 'shared'];

		yield 'link-local v4 (cloud metadata)' => ['169.254.169.254', 'link-local'];

		yield 'link-local v6' => ['fe80::1', 'link-local'];

		yield 'unique local v6' => ['fd12:3456::1', 'unique-local'];

		yield 'multicast' => ['239.1.1.1', 'multicast'];

		yield 'broadcast' => ['255.255.255.255', 'reserved'];

		yield 'documentation' => ['192.0.2.1', 'documentation'];

		yield 'v4-mapped loopback' => ['::ffff:127.0.0.1', 'loopback'];

		yield 'v4-mapped public' => ['::ffff:93.184.216.34', null];

		yield 'v4-compatible loopback' => ['::7f00:1', 'loopback'];

		yield 'NAT64 private' => ['64:ff9b::a00:1', 'private'];

		yield '6to4 link-local' => ['2002:a9fe:a9fe::1', 'link-local'];

		yield 'not an address' => ['example.com', 'invalid'];
	}

	/**
	 * A host is judged by the addresses it resolves to, whatever way it is written.
	 */
	#[DataProvider('provideAHostLeadingBackIsRefusedCases')]
	public function testAHostLeadingBackIsRefused(string $host): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OZ_HTTP_CLIENT_ADDRESS_REFUSED');

		new AddressGuard()->addressesOf($host);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideAHostLeadingBackIsRefusedCases(): iterable
	{
		yield 'loopback literal' => ['127.0.0.1'];

		yield 'v6 literal' => ['[::1]'];

		yield 'a name of this machine' => ['localhost'];

		yield 'loopback as a number' => ['2130706433'];

		yield 'loopback shortened' => ['127.1'];

		yield 'metadata service' => ['169.254.169.254'];
	}

	public function testAHostOrARangeTheProjectAllowsIsReached(): void
	{
		self::assertSame(['127.0.0.1'], new AddressGuard(['127.0.0.0/8'])->addressesOf('127.0.0.1'));
		self::assertContains('127.0.0.1', new AddressGuard(['localhost'])->addressesOf('localhost'));
		self::assertTrue(new AddressGuard(['10.0.0.0/8'])->allowsHost('10.2.3.4'));
		self::assertFalse(new AddressGuard(['10.0.0.0/8'])->allowsHost('192.168.1.1'));
	}

	#[DataProvider('provideAnAddressOfAnotherKindIsRefusedCases')]
	public function testAnAddressOfAnotherKindIsRefused(string $url): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OZ_HTTP_CLIENT_URL_NOT_ALLOWED');

		new HttpClient()->request('GET', $url);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideAnAddressOfAnotherKindIsRefusedCases(): iterable
	{
		yield 'another scheme' => ['file:///etc/passwd'];

		yield 'gopher' => ['gopher://example.com/'];

		yield 'no host' => ['https:///path'];

		yield 'credentials in the address' => ['https://user:pass@example.com/'];
	}

	public function testPlainHttpIsRefusedWhereOnlyHttpsIs(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OZ_HTTP_CLIENT_URL_NOT_ALLOWED');

		new HttpClient(https_only: true)->request('GET', 'http://example.com/');
	}

	public function testAServerOnThisMachineIsCalledOnlyWhenAllowed(): void
	{
		$url = self::serve() . '/hello?x=1';

		try {
			new HttpClient()->request('GET', $url);
			self::fail('refused by default');
		} catch (RuntimeException $e) {
			self::assertSame('OZ_HTTP_CLIENT_ADDRESS_REFUSED', $e->getMessage());
		}

		$response = self::client()->request('POST', $url, ['X-Test' => 'yes'], 'body');

		self::assertSame(200, $response->status);
		self::assertSame(['method' => 'POST', 'uri' => '/hello?x=1', 'host' => '127.0.0.1:' . self::$port, 'test' => 'yes', 'body' => 'body'], $response->json());
		self::assertSame('application/json', $response->header('Content-Type'));
	}

	/**
	 * Each redirection is judged as the first call is: one to a private address is refused before
	 * anything is sent there.
	 */
	public function testARedirectionIsJudgedAgain(): void
	{
		$base = self::serve();

		self::assertSame(302, self::client()->request('GET', $base . '/to?url=' . \urlencode($base . '/hello'))->status);

		$followed = self::client(2)->request('POST', $base . '/to?url=' . \urlencode('/hello'), [], 'body');

		self::assertSame('GET', $followed->json()['method'] ?? null, 'a POST redirected by a 302 is followed by a GET');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OZ_HTTP_CLIENT_ADDRESS_REFUSED');

		self::client(2)->request('GET', $base . '/to?url=' . \urlencode('http://10.0.0.1/'));
	}

	public function testAnAnswerLargerThanTheLimitFails(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OZ_HTTP_CLIENT_FAILED');

		new HttpClient(max_body: 10, guard: new AddressGuard(['127.0.0.1']))->request('GET', self::serve() . '/hello');
	}

	private static function client(int $max_redirects = 0): HttpClient
	{
		return new HttpClient(max_redirects: $max_redirects, guard: new AddressGuard(['127.0.0.1']));
	}

	/**
	 * A server on this machine answering what it was sent, or redirecting to `url`.
	 */
	private static function serve(): string
	{
		if (null === self::$server) {
			self::$dir = \sys_get_temp_dir() . '/oz_http_client_' . \getmypid();

			@\mkdir(self::$dir);
			\file_put_contents(self::$dir . '/router.php', <<<'PHP'
				<?php
				if (str_starts_with($_SERVER['REQUEST_URI'], '/to')) {
					header('Location: ' . $_GET['url'], true, 302);
					return;
				}
				header('Content-Type: application/json');
				echo json_encode([
					'method' => $_SERVER['REQUEST_METHOD'],
					'uri'    => $_SERVER['REQUEST_URI'],
					'host'   => $_SERVER['HTTP_HOST'] ?? null,
					'test'   => $_SERVER['HTTP_X_TEST'] ?? null,
					'body'   => file_get_contents('php://input'),
				]);
				PHP);

			$socket     = \stream_socket_server('tcp://127.0.0.1:0');
			self::$port = (int) \substr((string) \stream_socket_get_name($socket, false), \strlen('127.0.0.1:'));

			\fclose($socket);

			self::$server = new Process([\PHP_BINARY, '-S', '127.0.0.1:' . self::$port, self::$dir . '/router.php']);
			self::$server->start();

			for ($i = 0; $i < 50 && false === @\fsockopen('127.0.0.1', self::$port); ++$i) {
				\usleep(100000);
			}
		}

		return 'http://127.0.0.1:' . self::$port;
	}
}
