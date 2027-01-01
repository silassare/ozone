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
use OZONE\Core\Testing\OZTestProject;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * An authentication as another user, against a served project: granted from a signed-in session
 * by a route of the project's around `ActingAs::grant()`, accepted from its origin only, unscoped,
 * refused by every account route, never granting again, and ended with the session that granted it.
 *
 * @internal
 */
#[CoversNothing]
final class ActingAsTest extends TestCase
{
	private const string DB_FILE       = 'acting_as_test.sqlite';
	private const string USER_EMAIL    = 'jane.doe@example.com';
	private const string USER_PASSWORD = 'Jane_Pass_42';
	private const string OTHER_EMAIL   = 'john.doe@example.com';
	private const string SUPER_EMAIL   = 'sam.root@example.com';
	private const string ORIGIN        = 'http://preview.example.com';
	private const string OTHER_ORIGIN  = 'http://evil.example.com';

	private static ?OZTestProject $project = null;

	private static ?Process $server = null;

	private static int $port = 0;

	private static string $host = '127.0.0.1';

	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		$project = OZTestProject::create('acting-as', fresh: true);
		$path    = $project->getPath();

		$project->writeEnv([
			'OZ_DB_RDBMS' => 'sqlite',
			'OZ_DB_HOST'  => $path . \DIRECTORY_SEPARATOR . self::DB_FILE,
		]);

		$ns = $project->getNamespace();
		$project->writeFileFromStub('ActingAsRoutesProvider', 'app/ActingAsRoutesProvider.php', ['namespace' => $ns]);
		$project->setSetting('oz.routes.api', "{$ns}\\ActingAsRoutesProvider", true);
		// In no list by default: the project that previews adds it.
		$project->setSetting('oz.auth', 'OZ_AUTH_API_AUTH_METHODS', ['Acting_As', 'Bearer', 'ApiKey_Header', 'Session']);

		// Both may call the API, so what refuses the other one is the authentication, not the CORS policy.
		$project->setSetting('oz.request', 'OZ_CORS_ALLOWED_ORIGIN', ['self', self::ORIGIN, self::OTHER_ORIGIN]);

		$project->oz('db', 'build', '--build-all', '--class-only')->mustRun();
		$project->oz('migrations', 'create', '--force', '--label=initial')->mustRun();
		$project->oz('migrations', 'run', '--skip-backup')->mustRun();

		self::seedCountry($project, 'BJ');

		foreach (
			[
				['Mrs', 'Jane', self::USER_EMAIL, 'Female'],
				['Mr', 'John', self::OTHER_EMAIL, 'Male'],
				['Mr', 'Sam', self::SUPER_EMAIL, 'Male'],
			] as [$civility, $first, $email, $gender]
		) {
			$project->oz(
				'auth-users',
				'add',
				'--civility=' . $civility,
				'--display_name=' . $first . ' Doe',
				'--first_name=' . $first,
				'--last_name=Doe',
				'--email=' . $email,
				'--gender=' . $gender,
				'--birth_date=1990-05-17',
				'--pass=' . self::USER_PASSWORD,
				'--cc2=BJ',
			)->mustRun();
		}

		$project->oz('auth-users', 'grant', '--user=' . self::SUPER_EMAIL, '--role=super-admin')->mustRun();

		try {
			[$server, , $port] = $project->startServer('api', self::$host);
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
		if (self::$server?->isRunning()) {
			self::$server->stop(3);
		}

		self::$project?->destroy();

		self::$server  = null;
		self::$project = null;

		parent::tearDownAfterClass();
	}

	/**
	 * Granted, it is the other user, unscoped, carrying who granted it; the grant was an event.
	 */
	public function testTheGrantedUserIsActedAsFromItsOrigin(): void
	{
		$jane    = $this->signIn();
		$granted = $this->data('POST', '/test-acting-as/grant', ['email' => self::OTHER_EMAIL, 'origin' => self::ORIGIN], $jane);
		$token   = $granted['granted']['token'];

		self::assertSame('x-ozone-acting-as', $granted['granted']['header']);
		self::assertCount(1, $granted['events']);
		self::assertSame(self::ORIGIN, $granted['events'][0]['origin']);
		self::assertSame($granted['granted']['ref'], $granted['events'][0]['ref']);
		self::assertNotSame($granted['events'][0]['granted_by'], $granted['events'][0]['acting_as']);
		self::assertStringNotContainsString($token, \json_encode($granted['events'], \JSON_THROW_ON_ERROR));

		$me = $this->data('GET', '/test-acting-as/whoami', [], self::actingAs($token, self::ORIGIN));

		self::assertTrue($me['acting_as']);
		self::assertFalse($me['scoped']);
		self::assertSame($granted['events'][0]['acting_as']['auth_user_id'], $me['user']);
		self::assertSame($granted['events'][0]['granted_by']['auth_user_id'], $me['acting_for']);
	}

	/**
	 * Never as someone with more power, whatever route grants it: a super admin, by a user who is
	 * not one, is refused with the reason.
	 */
	public function testAUserWithMorePowerIsRefused(): void
	{
		[$status, $body] = $this->request('POST', '/test-acting-as/grant', [
			'email'  => self::SUPER_EMAIL,
			'origin' => self::ORIGIN,
		], $this->signIn());
		$answer          = \json_decode($body, true);

		self::assertSame(403, $status, $body);
		self::assertSame('OZ_AUTH_ACTING_AS_MORE_POWER', $answer['msg'] ?? null, $body);
	}

	public function testAnotherOriginOrNoneIsRefused(): void
	{
		$token = $this->grant($this->signIn());

		foreach ([self::OTHER_ORIGIN, null] as $origin) {
			[$status, $body] = $this->request('GET', '/test-acting-as/whoami', [], self::actingAs($token, $origin));

			self::assertSame(403, $status, $body);
			self::assertSame('OZ_AUTH_NOT_AUTHORIZED', \json_decode($body, true)['msg'] ?? null, $body);
		}
	}

	/**
	 * Every account route refuses it, the grant included.
	 */
	public function testEveryAccountRouteRefusesIt(): void
	{
		$acting = self::actingAs($this->grant($this->signIn()), self::ORIGIN);

		foreach (
			[
				['GET', '/sessions', []],
				['POST', '/sessions/others/end', []],
				['GET', '/2fa', []],
				['POST', '/2fa/totp/start', []],
				['GET', '/passkeys', []],
				['POST', '/password/edit/self', ['pass' => 'x', 'pass_new' => 'y', 'pass_confirm' => 'y']],
				['POST', '/logout', []],
				['POST', '/login', self::credentials()],
			] as [$method, $path, $fields]
		) {
			[$status, $body] = $this->request($method, $path, $fields, $acting);

			self::assertSame(403, $status, $method . ' ' . $path . ': ' . $body);
			self::assertSame('OZ_AUTH_ACTING_AS_REFUSED', \json_decode($body, true)['msg'] ?? null, $method . ' ' . $path);
		}

		// Granting again needs a signed-in session, which acting as someone is not.
		[$status, $body] = $this->request('POST', '/test-acting-as/grant', ['email' => self::USER_EMAIL, 'origin' => self::ORIGIN], $acting);

		self::assertSame(403, $status, $body);
	}

	public function testItEndsWithTheSessionThatGrantedIt(): void
	{
		$jane   = $this->signIn();
		$acting = self::actingAs($this->grant($jane), self::ORIGIN);

		$this->data('GET', '/test-acting-as/whoami', [], $acting);
		$this->data('POST', '/logout', [], $jane);

		[$status, $body] = $this->request('GET', '/test-acting-as/whoami', [], $acting);

		self::assertSame(403, $status, $body);
	}

	public function testItLastsMinutesAtMost(): void
	{
		[$status, $body] = $this->request(
			'POST',
			'/test-acting-as/grant',
			['email' => self::OTHER_EMAIL, 'origin' => self::ORIGIN, 'lifetime' => 901],
			$this->signIn()
		);

		self::assertNotSame(200, $status, $body);
	}

	private function grant(array $session): string
	{
		return $this->data('POST', '/test-acting-as/grant', ['email' => self::OTHER_EMAIL, 'origin' => self::ORIGIN], $session)['granted']['token'];
	}

	/**
	 * A request carrying an acting-as token, from an origin or none.
	 *
	 * @return array{sid: string, xsrf: string, ua: null|string, origin?: string, acting_as: string}
	 */
	private static function actingAs(string $token, ?string $origin): array
	{
		$session = self::none() + ['acting_as' => $token];

		if (null !== $origin) {
			$session['origin'] = $origin;
		}

		return $session;
	}

	/**
	 * @return array<string, string>
	 */
	private static function credentials(): array
	{
		return [
			'auth_user_type'             => 'user',
			'auth_user_identifier_type'  => 'email',
			'auth_user_identifier_value' => self::USER_EMAIL,
			'auth_user_password'         => self::USER_PASSWORD,
		];
	}

	/**
	 * @return array{sid: string, xsrf: string, ua: null|string}
	 */
	private function signIn(?string $user_agent = null): array
	{
		[$status, $body, $headers] = $this->request('POST', '/login', self::credentials(), self::none($user_agent));

		self::assertSame(200, $status, $body);

		return self::session($headers, $user_agent);
	}

	/**
	 * No session at all.
	 *
	 * @return array{sid: string, xsrf: string, ua: null|string}
	 */
	private static function none(?string $user_agent = null): array
	{
		return ['sid' => '', 'xsrf' => '', 'ua' => $user_agent];
	}

	/**
	 * The session an answer opened.
	 *
	 * @param list<string> $headers
	 *
	 * @return array{sid: string, xsrf: string, ua: null|string}
	 */
	private static function session(array $headers, ?string $user_agent = null): array
	{
		$cookies = self::cookies($headers);

		self::assertNotEmpty($cookies['OZONE_SID'] ?? null, \implode("\n", $headers));
		self::assertNotEmpty($cookies['XSRF-TOKEN'] ?? null, \implode("\n", $headers));

		return ['sid' => $cookies['OZONE_SID'], 'xsrf' => $cookies['XSRF-TOKEN'], 'ua' => $user_agent];
	}

	/**
	 * What a request that must succeed answered.
	 *
	 * @param array<string, mixed>                         $fields
	 * @param array{sid: string, xsrf: string, ua: ?string, origin?: string, acting_as?: string} $session
	 *
	 * @return array<string, mixed>
	 */
	private function data(string $method, string $path, array $fields, array $session): array
	{
		[$status, $body] = $this->request($method, $path, $fields, $session);

		self::assertSame(200, $status, $method . ' ' . $path . ': ' . $body);

		$data = \json_decode($body, true)['data'] ?? null;

		self::assertIsArray($data, $body);

		return $data;
	}

	/**
	 * @param array<string, mixed>                         $fields
	 * @param array{sid: string, xsrf: string, ua: ?string, origin?: string, acting_as?: string} $session
	 *
	 * @return array{0: int, 1: string, 2: list<string>}
	 */
	private function request(string $method, string $path, array $fields, array $session): array
	{
		$url = 'http://' . self::$host . ':' . self::$port . $path;

		$header = "Accept: application/json\r\n";

		if ('' !== $session['sid']) {
			$header .= 'Cookie: OZONE_SID=' . $session['sid'] . "\r\n"
				. 'X-XSRF-TOKEN: ' . $session['xsrf'] . "\r\n";
		}

		if (null !== $session['ua']) {
			$header .= 'User-Agent: ' . $session['ua'] . "\r\n";
		}

		if (isset($session['acting_as'])) {
			$header .= 'X-OZone-Acting-As: ' . $session['acting_as'] . "\r\n";
		}

		if (isset($session['origin'])) {
			$header .= 'Origin: ' . $session['origin'] . "\r\n";
		}

		$opts = [
			'method'          => $method,
			'timeout'         => 10,
			'ignore_errors'   => true,
			'follow_location' => false,
			'header'          => $header,
		];

		if ([] !== $fields) {
			$opts['content'] = \http_build_query($fields);
			$opts['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
		}

		$body    = @\file_get_contents($url, false, \stream_context_create(['http' => $opts]));
		$headers = \http_get_last_response_headers() ?? [];

		if (false === $body) {
			return [0, '', []];
		}

		$status = 0;

		if (!empty($headers[0]) && \preg_match('/HTTP\/\d+(?:\.\d+)? (\d+)/', $headers[0], $m)) {
			$status = (int) $m[1];
		}

		return [$status, $body, $headers];
	}

	/**
	 * @param list<string> $headers
	 *
	 * @return array<string, string>
	 */
	private static function cookies(array $headers): array
	{
		$cookies = [];

		foreach ($headers as $header) {
			if (\preg_match('~^Set-Cookie:\s*([^=;]+)=([^;]*)~i', $header, $m)) {
				$cookies[\urldecode($m[1])] = \urldecode($m[2]);
			}
		}

		return $cookies;
	}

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
