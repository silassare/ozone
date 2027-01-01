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

namespace OZONE\Tests\Integration\Auth;

use Override;
use OZONE\Core\Auth\Identity\Providers\OidcIdentityProvider;
use OZONE\Core\Testing\OZTestProject;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Signs in with an external identity against a served project and an OpenID Connect provider run on
 * this machine (`Stubs/FakeIdentityProvider`): a browser's whole round trip, by its cookies, from
 * the start to the result.
 *
 * @internal
 */
#[CoversNothing]
final class IdentitySignInTest extends TestCase
{
	private const string DB_FILE       = 'identity_test.sqlite';
	private const string USER_EMAIL    = 'jane.doe@example.com';
	private const string USER_PASSWORD = 'Jane_Pass_42';
	private const string HOST          = '127.0.0.1';

	private static ?OZTestProject $project = null;

	private static ?Process $server = null;

	private static ?Process $idp = null;

	private static int $port = 0;

	private static string $idp_dir = '';

	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$idp_dir = \sys_get_temp_dir() . '/oz_fake_idp_' . \getmypid();

		@\mkdir(self::$idp_dir);

		$idp_port  = self::freePort();
		self::$idp = new Process(
			[\PHP_BINARY, '-S', self::HOST . ':' . $idp_port, __DIR__ . '/../Stubs/FakeIdentityProvider/router.php'],
			null,
			['FAKE_IDP_DIR' => self::$idp_dir]
		);
		self::$idp->start();

		$project = OZTestProject::create('identity', fresh: true);
		$path    = $project->getPath();

		$project->writeEnv([
			'OZ_DB_RDBMS' => 'sqlite',
			'OZ_DB_HOST'  => $path . \DIRECTORY_SEPARATOR . self::DB_FILE,
		]);

		$project->setSetting('oz.auth.identity.providers', 'acme', [
			'provider'      => OidcIdentityProvider::class,
			'label'         => 'Acme',
			'issuer'        => 'http://' . self::HOST . ':' . $idp_port,
			'client_id'     => 'fake-client',
			'client_secret' => 'fake-secret',
		]);
		$project->setSetting('oz.http.client', 'OZ_HTTP_CLIENT_ALLOWED_PRIVATE', [self::HOST]);

		$project->oz('db', 'build', '--build-all', '--class-only')->mustRun();
		$project->oz('migrations', 'create', '--force', '--label=initial')->mustRun();
		$project->oz('migrations', 'run', '--skip-backup')->mustRun();

		self::seedCountry($project, 'BJ');

		$project->oz(
			'auth-users',
			'add',
			'--civility=Mrs',
			'--display_name=Jane Doe',
			'--first_name=Jane',
			'--last_name=Doe',
			'--email=' . self::USER_EMAIL,
			'--gender=Female',
			'--birth_date=1990-05-17',
			'--pass=' . self::USER_PASSWORD,
			'--cc2=BJ',
		)->mustRun();

		try {
			[$server, , $port] = $project->startServer('api', self::HOST);
		} catch (RuntimeException $e) {
			$project->destroy();
			self::fail($e->getMessage());
		}

		self::$project = $project;
		self::$server  = $server;
		self::$port    = $port;
	}

	#[Override]
	public static function tearDownAfterClass(): void
	{
		self::$server?->stop(3);
		self::$idp?->stop(1);
		self::$project?->destroy();

		foreach (\glob(self::$idp_dir . '/*') ?: [] as $file) {
			@\unlink($file);
		}

		@\rmdir(self::$idp_dir);

		self::$server  = null;
		self::$idp     = null;
		self::$project = null;

		parent::tearDownAfterClass();
	}

	public function testAnIdentityNoAccountHoldsIsNotLinkedByDefault(): void
	{
		$jar = [];

		self::identity('stranger-1', 'stranger@example.com');

		[, $result] = $this->flow($jar);

		self::assertSame('OZ_IDENTITY_NOT_LINKED', $result['msg'] ?? null, \json_encode($result));
	}

	public function testAnEmailAnAccountHoldsIsRefusedByDefault(): void
	{
		$jar = [];

		self::identity('jane-elsewhere', self::USER_EMAIL);

		[, $result] = $this->flow($jar);

		self::assertSame('OZ_IDENTITY_EMAIL_TAKEN', $result['msg'] ?? null, \json_encode($result));
	}

	/**
	 * Linked by its signed-in owner, an identity signs them in; unlinked, it no longer does.
	 */
	public function testALinkedIdentitySignsItsOwnerIn(): void
	{
		$owner = [];

		[$status, $body] = $this->request('POST', '/login', $owner, [
			'auth_user_type'             => 'user',
			'auth_user_identifier_type'  => 'email',
			'auth_user_identifier_value' => self::USER_EMAIL,
			'auth_user_password'         => self::USER_PASSWORD,
		]);

		self::assertSame(200, $status, $body);

		self::identity('jane-at-acme', self::USER_EMAIL);

		[, $result] = $this->flow($owner, 'link');

		self::assertSame('OZ_IDENTITY_LINKED', $result['msg'] ?? null, \json_encode($result));

		$browser = [];

		[, $result] = $this->flow($browser);

		self::assertSame(0, $result['error'] ?? null, \json_encode($result));
		self::assertSame(self::USER_EMAIL, $result['data']['user']['user_email'] ?? null, \json_encode($result));

		[, $body] = $this->request('GET', '/auth/identities', $browser);
		$items    = \json_decode($body, true)['data']['items'] ?? null;

		self::assertIsArray($items, $body);
		self::assertCount(1, $items, $body);
		self::assertSame('acme', $items[0]['provider'] ?? null, $body);

		// The password is another way in: the link may go.
		[$status, $body] = $this->request('POST', '/auth/identities/' . (string) ($items[0]['id'] ?? '') . '/delete', $browser);

		self::assertSame(200, $status, $body);

		$again = [];

		[, $result] = $this->flow($again);

		// Its email is still the account's, which an identity not linked never signs in to by default.
		self::assertSame('OZ_IDENTITY_EMAIL_TAKEN', $result['msg'] ?? null, \json_encode($result));
	}

	/**
	 * The provider's answer is taken only by the browser that started the flow, with its state.
	 */
	public function testAnAnswerOfAnotherFlowIsRefused(): void
	{
		self::identity('stranger-2', 'stranger2@example.com');

		$jar      = [];
		$callback = $this->callbackOf($jar);

		$other           = [];
		[$status, $body] = $this->request('GET', $callback, $other);

		self::assertSame(403, $status, $body);
		self::assertSame('OZ_IDENTITY_FLOW_INVALID', \json_decode($body, true)['msg'] ?? null, $body);

		$forged          = (string) \preg_replace('~state=[^&]+~', 'state=forged', $callback);
		[$status, $body] = $this->request('GET', $forged, $jar);

		self::assertSame(403, $status, $body);
		self::assertSame('OZ_IDENTITY_FLOW_INVALID', \json_decode($body, true)['msg'] ?? null, $body);
	}

	/**
	 * A HEAD changes nothing: it takes neither the flow nor its result from the browser whose they are.
	 */
	public function testAHeadRequestLeavesTheFlowToItsBrowser(): void
	{
		self::identity('stranger-3', 'stranger3@example.com');

		$jar      = [];
		$callback = $this->callbackOf($jar);

		self::assertSame(405, $this->request('HEAD', '/auth/identity/acme/start?next=/', $jar)[0]);
		self::assertSame(405, $this->request('HEAD', $callback, $jar)[0]);

		[$status, $body] = $this->request('GET', $callback, $jar);

		self::assertContains($status, [301, 302, 303], $body);
		self::assertSame(405, $this->request('HEAD', '/auth/identity/result', $jar)[0]);

		[$status, $body] = $this->request('GET', '/auth/identity/result', $jar);

		self::assertNotSame(404, $status, $body);
		self::assertNotSame('OZ_IDENTITY_NO_RESULT', \json_decode($body, true)['msg'] ?? null, $body);
	}

	/**
	 * The claims the provider answers the next sign-in with.
	 */
	private static function identity(string $sub, string $email): void
	{
		\file_put_contents(self::$idp_dir . '/identity.json', \json_encode([
			'sub'            => $sub,
			'email'          => $email,
			'email_verified' => true,
			'name'           => 'Someone',
		]));
	}

	/**
	 * A whole flow, as a browser goes through it: the start, the provider, the callback, the result.
	 *
	 * @param array<string, string> $jar
	 *
	 * @return array{0: int, 1: array<array-key, mixed>}
	 */
	private function flow(array &$jar, string $intent = 'sign-in'): array
	{
		$callback = $this->callbackOf($jar, $intent);

		[$status, $body] = $this->request('GET', $callback, $jar);

		self::assertContains($status, [301, 302, 303], $body);

		[$status, $body] = $this->request('GET', '/auth/identity/result', $jar);

		return [$status, (array) \json_decode($body, true)];
	}

	/**
	 * Starts a flow and goes through the provider, up to the callback address it sends back to.
	 *
	 * @param array<string, string> $jar
	 */
	private function callbackOf(array &$jar, string $intent = 'sign-in'): string
	{
		[$status, $body, $headers] = $this->request('GET', '/auth/identity/acme/start?' . \http_build_query([
			'next'   => '/',
			'intent' => $intent,
		]), $jar);

		self::assertSame(302, $status, $body);

		[$status, $body, $headers] = $this->request('GET', (string) self::header($headers, 'Location'), $jar);

		self::assertSame(302, $status, $body);

		return (string) self::header($headers, 'Location');
	}

	/**
	 * Sends a request with the cookies of a jar, and keeps those the answer sets.
	 *
	 * @param array<string, string> $jar
	 * @param array<string, string> $fields
	 *
	 * @return array{0: int, 1: string, 2: list<string>}
	 */
	private function request(string $method, string $url, array &$jar, array $fields = []): array
	{
		if (\str_starts_with($url, '/')) {
			$url = 'http://' . self::HOST . ':' . self::$port . $url;
		}

		$header = "Accept: application/json\r\n";

		if ([] !== $jar) {
			$header .= 'Cookie: ' . \http_build_query($jar, '', '; ') . "\r\n";

			if (isset($jar['XSRF-TOKEN'])) {
				$header .= 'X-XSRF-TOKEN: ' . $jar['XSRF-TOKEN'] . "\r\n";
			}
		}

		$opts = [
			'method'          => $method,
			'timeout'         => 15,
			'ignore_errors'   => true,
			'follow_location' => 0,
			'header'          => $header,
		];

		if ([] !== $fields) {
			$opts['content'] = \http_build_query($fields);
			$opts['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
		}

		$body    = (string) @\file_get_contents($url, false, \stream_context_create(['http' => $opts]));
		$headers = \http_get_last_response_headers() ?? [];
		$status  = 0;

		foreach ($headers as $line) {
			if (1 === \preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m)) {
				$status = (int) $m[1];
			} elseif (1 === \preg_match('~^Set-Cookie:\s*([^=;]+)=([^;]*)~i', $line, $m)) {
				$jar[\urldecode($m[1])] = \urldecode($m[2]);
			}
		}

		return [$status, $body, $headers];
	}

	/**
	 * @param list<string> $headers
	 */
	private static function header(array $headers, string $name): ?string
	{
		foreach ($headers as $line) {
			if (0 === \stripos($line, $name . ':')) {
				return \trim(\substr($line, \strlen($name) + 1));
			}
		}

		return null;
	}

	private static function freePort(): int
	{
		$socket = \stream_socket_server('tcp://' . self::HOST . ':0');
		$name   = (string) \stream_socket_get_name($socket, false);

		\fclose($socket);

		return (int) \substr($name, \strrpos($name, ':') + 1);
	}

	/**
	 * Seeds a country, which `oz auth-users add` requires.
	 */
	private static function seedCountry(OZTestProject $project, string $cc2): void
	{
		$pdo = new PDO(
			'sqlite:' . $project->getPath() . \DIRECTORY_SEPARATOR . self::DB_FILE,
			null,
			null,
			[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
		);

		// Generated projects use a random table prefix.
		$table = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE '%oz_countries'")
			->fetchColumn();

		self::assertIsString($table);

		$now = (string) \time();

		$pdo->prepare(\sprintf(
			'INSERT INTO "%s" (country_cc2, country_calling_code, country_name, country_name_real, country_data,'
				. ' country_is_valid, country_created_at, country_updated_at, country_deleted, country_deleted_at)'
				. ' VALUES (?, ?, ?, ?, ?, 1, ?, ?, 0, NULL)',
			$table
		))->execute([$cc2, '+229', 'Benin', 'Benin', '{}', $now, $now]);
	}
}
