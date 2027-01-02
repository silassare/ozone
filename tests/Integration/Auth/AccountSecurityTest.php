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
use OZONE\Core\Auth\TwoFactor\TOTP;
use OZONE\Core\Testing\OZTestProject;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * What a signed-in user does to their own account's security, against a served project: turning
 * two-step sign-in on with an authenticator app and off again, seeing their sessions and ending
 * them, and the passkey routes up to what only a browser's authenticator can answer.
 *
 * @internal
 */
#[CoversNothing]
final class AccountSecurityTest extends TestCase
{
	private const string DB_FILE       = 'account_security_test.sqlite';
	private const string USER_EMAIL    = 'jane.doe@example.com';
	private const string USER_PASSWORD = 'Jane_Pass_42';
	private const string FIREFOX       = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';
	private const string SAFARI        = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15'
		. ' (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1';

	private static ?OZTestProject $project = null;

	private static ?Process $server = null;

	private static int $port = 0;

	private static string $host = '127.0.0.1';

	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		$project = OZTestProject::create('account-security', fresh: true);
		$path    = $project->getPath();

		$project->writeEnv([
			'OZ_DB_RDBMS' => 'sqlite',
			'OZ_DB_HOST'  => $path . \DIRECTORY_SEPARATOR . self::DB_FILE,
		]);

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
	 * Nobody signed in is refused by every route of the account's own security.
	 */
	public function testEveryRouteWantsSomebodySignedIn(): void
	{
		$anonymous = self::none();

		foreach (
			[
				['GET', '/2fa'],
				['POST', '/2fa/totp/start'],
				['GET', '/sessions'],
				['POST', '/sessions/others/end'],
				['GET', '/passkeys'],
				['POST', '/passkeys/register/options'],
			] as [$method, $path]
		) {
			[$status, $body] = $this->request($method, $path, [], $anonymous);

			self::assertContains($status, [401, 403], $method . ' ' . $path . ': ' . $body);
		}
	}

	/**
	 * Set up with the app's first code, then asked for at sign-in, then turned off with the password.
	 */
	public function testTwoStepSignInIsTurnedOnAndOff(): void
	{
		$session = $this->signIn();

		self::assertFalse($this->data('GET', '/2fa', [], $session)['enabled']);

		// No setup started: there is nothing to confirm.
		[$status, $body] = $this->request('POST', '/2fa/totp/confirm', ['code' => '123456'], $session);

		self::assertSame('OZ_2FA_SETUP_NOT_STARTED', \json_decode($body, true)['msg'] ?? null, $status . $body);

		self::assertFalse($this->data('GET', '/2fa', [], $session)['pending']);

		$started = $this->data('POST', '/2fa/totp/start', [], $session);
		$secret  = $started['secret'];

		self::assertTrue($this->data('GET', '/2fa', [], $session)['pending']);

		self::assertIsString($secret);
		self::assertStringStartsWith('otpauth://totp/', $started['uri']);
		self::assertStringContainsString('secret=' . $secret, $started['uri']);
		self::assertStringContainsString(\rawurlencode(':' . self::USER_EMAIL) . '?', $started['uri']);

		// A wrong code leaves it off.
		$wrong = '000000' === TOTP::compute($secret) ? '111111' : '000000';

		[, $body] = $this->request('POST', '/2fa/totp/confirm', ['code' => $wrong], $session);

		self::assertSame('OZ_2FA_CODE_INVALID', \json_decode($body, true)['msg'] ?? null, $body);
		self::assertFalse($this->data('GET', '/2fa', [], $session)['enabled']);

		$this->data('POST', '/2fa/totp/confirm', ['code' => TOTP::compute($secret)], $session);

		$state = $this->data('GET', '/2fa', [], $session);

		self::assertTrue($state['enabled']);
		self::assertSame('totp', $state['method']);
		self::assertFalse($state['pending']);

		// Signing in again now asks for the code.
		[$status, $body] = $this->request('POST', '/login', self::credentials(), self::none());

		self::assertSame(401, $status, $body);
		self::assertSame('OZ_2FA_REQUIRED', \json_decode($body, true)['msg'] ?? null, $body);

		// Turned off only with the password.
		[, $body] = $this->request('POST', '/2fa/off', ['pass' => 'not-' . self::USER_PASSWORD], $session);

		self::assertSame('OZ_FIELD_PASS_INVALID', \json_decode($body, true)['msg'] ?? null, $body);
		self::assertTrue($this->data('GET', '/2fa', [], $session)['enabled']);

		$this->data('POST', '/2fa/off', ['pass' => self::USER_PASSWORD], $session);

		self::assertFalse($this->data('GET', '/2fa', [], $session)['enabled']);
	}

	/**
	 * Each session is named by the browser it was opened in, this one is said, and the others end.
	 */
	public function testSessionsAreListedAndEnded(): void
	{
		$here  = $this->signIn(self::FIREFOX);
		$phone = $this->signIn(self::SAFARI);
		$third = $this->signIn(self::FIREFOX);

		$items = $this->data('GET', '/sessions', [], $here)['items'];
		$mine  = \array_values(\array_filter($items, static fn (array $one): bool => $one['current']));
		$ios   = \array_values(\array_filter($items, static fn (array $one): bool => 'iOS' === $one['os']));

		self::assertGreaterThanOrEqual(3, \count($items));
		self::assertCount(1, $mine);
		self::assertSame(['Firefox', 'Linux'], [$mine[0]['browser'], $mine[0]['os']]);
		self::assertSame(self::$host, $mine[0]['ip']);
		self::assertNotEmpty($ios);
		self::assertSame('Safari', $ios[0]['browser']);
		self::assertMatchesRegularExpression('~^[a-f0-9]{64}$~', $ios[0]['ref']);

		// The phone's session ends: it is signed out, and the others are not.
		$this->data('POST', '/sessions/' . $ios[0]['ref'] . '/end', [], $here);

		[$status] = $this->request('GET', '/sessions', [], $phone);

		self::assertContains($status, [401, 403]);
		self::assertSame(200, $this->request('GET', '/sessions', [], $third)[0]);

		// A reference that names none of this user's sessions.
		[$status, $body] = $this->request('POST', '/sessions/' . \str_repeat('a', 64) . '/end', [], $here);

		self::assertSame(404, $status, $body);

		// All the others: only this one is left.
		$this->data('POST', '/sessions/others/end', [], $here);

		self::assertContains($this->request('GET', '/sessions', [], $third)[0], [401, 403]);

		$left = $this->data('GET', '/sessions', [], $here)['items'];

		self::assertIsArray($left);
		self::assertCount(1, $left);
		self::assertTrue($left[0]['current']);
	}

	/**
	 * The options a browser is handed to make a passkey: this host, a fresh challenge, the user
	 * named by an identifier and handled by opaque bytes, and the two algorithms OZone checks.
	 */
	public function testPasskeyRegistrationOptions(): void
	{
		$session = $this->signIn();

		self::assertSame([], $this->data('GET', '/passkeys', [], $session)['items']);

		$options = $this->data('POST', '/passkeys/register/options', [], $session);
		$again   = $this->data('POST', '/passkeys/register/options', [], $session);

		self::assertSame(self::$host, $options['rp']['id']);
		self::assertMatchesRegularExpression('~^[A-Za-z0-9_-]{43}$~', $options['challenge']);
		self::assertNotSame($options['challenge'], $again['challenge']);
		self::assertSame(self::USER_EMAIL, $options['user']['name']);
		self::assertSame($options['user']['id'], $again['user']['id']);
		$handle = \base64_decode(\strtr($options['user']['id'], '-_', '+/'), true);

		self::assertIsString($handle);
		self::assertStringNotContainsString('jane', \strtolower($handle));
		self::assertSame([-7, -257], \array_column($options['pubKeyCredParams'], 'alg'));
		self::assertSame('required', $options['authenticatorSelection']['userVerification']);
		self::assertSame([], $options['excludeCredentials']);

		// A page of another site, which the project does not let call its API, is refused before
		// it could name itself the relying party.
		$evil = $session + ['origin' => 'http://evil.example'];

		self::assertSame(403, $this->request('POST', '/passkeys/register/options', [], $evil)[0]);
	}

	/**
	 * An answer is checked against a challenge this session was given for that ceremony, and that
	 * challenge is gone once answered, whatever the answer was.
	 */
	public function testAPasskeyChallengeIsTakenOnce(): void
	{
		$garbage = ['credential' => ['id' => 'AAAA', 'response' => ['clientDataJSON' => 'AAAA']]];

		// No options asked first.
		[, $body] = $this->request('POST', '/passkeys/sign-in', $garbage, self::none());

		self::assertSame('OZ_PASSKEY_CHALLENGE_EXPIRED', \json_decode($body, true)['msg'] ?? null, $body);

		$anonymous = $this->anonymous();
		$options   = $this->data('POST', '/passkeys/sign-in/options', [], $anonymous);

		self::assertSame(self::$host, $options['rpId']);
		self::assertSame([], $options['allowCredentials']);

		// A registration's challenge does not answer a sign-in.
		$session = $this->signIn();

		$this->data('POST', '/passkeys/register/options', [], $session);

		[, $body] = $this->request('POST', '/passkeys/sign-in', $garbage, $session);

		self::assertSame('OZ_PASSKEY_CHALLENGE_EXPIRED', \json_decode($body, true)['msg'] ?? null, $body);

		// A credential no passkey has is refused, and the challenge went with it.
		[, $body] = $this->request('POST', '/passkeys/sign-in', $garbage, $anonymous);

		self::assertSame('OZ_PASSKEY_REFUSED', \json_decode($body, true)['msg'] ?? null, $body);

		[, $body] = $this->request('POST', '/passkeys/sign-in', $garbage, $anonymous);

		self::assertSame('OZ_PASSKEY_CHALLENGE_EXPIRED', \json_decode($body, true)['msg'] ?? null, $body);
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
	 * A session of its own, nobody signed in: the one asking for sign-in options opens.
	 *
	 * @return array{sid: string, xsrf: string, ua: null|string}
	 */
	private function anonymous(): array
	{
		[$status, $body, $headers] = $this->request('POST', '/passkeys/sign-in/options', [], self::none());

		self::assertSame(200, $status, $body);

		return self::session($headers);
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
	 * @param array{sid: string, xsrf: string, ua: ?string, origin?: string} $session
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
	 * @param array{sid: string, xsrf: string, ua: ?string, origin?: string} $session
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
