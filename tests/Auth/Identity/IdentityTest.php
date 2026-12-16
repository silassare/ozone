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

namespace OZONE\Tests\Auth\Identity;

use Override;
use OZONE\Core\App\Settings;
use OZONE\Core\Auth\AuthUsers;
use OZONE\Core\Auth\Identity\Enums\IdentityAccountMode;
use OZONE\Core\Auth\Identity\Enums\IdentityIntent;
use OZONE\Core\Auth\Identity\Enums\IdentityMatching;
use OZONE\Core\Auth\Identity\IdentityClaims;
use OZONE\Core\Auth\Identity\IdentityHttp;
use OZONE\Core\Auth\Identity\IdentityRequest;
use OZONE\Core\Auth\Identity\IdentityTokens;
use OZONE\Core\Auth\Identity\Providers\OidcIdentityProvider;
use OZONE\Core\Auth\Identity\UserIdentities;
use OZONE\Core\Auth\Interfaces\AuthUserInterface;
use OZONE\Core\Auth\Providers\EmailOwnershipVerificationProvider;
use OZONE\Core\Auth\VerificationPolicy;
use OZONE\Core\Crypt\Base64Url;
use OZONE\Core\Crypt\Jose\JsonWebKeySet;
use OZONE\Core\Crypt\Jose\Jwt;
use OZONE\Core\Crypt\Jose\PrivateKey;
use OZONE\Core\Crypt\Jose\PublicKey;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Http\Client\AddressGuard;
use OZONE\Core\Http\Client\HttpClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Class IdentityTest.
 *
 * What signing in with an external identity decides without a provider to call: the shapes read
 * and written, the ID token's checks, and the rules per auth user type. The flow against a provider
 * is the integration suite's.
 *
 * @internal
 */
#[CoversClass(IdentityClaims::class)]
#[CoversClass(IdentityRequest::class)]
#[CoversClass(IdentityTokens::class)]
#[CoversClass(IdentityHttp::class)]
#[CoversClass(OidcIdentityProvider::class)]
#[CoversClass(UserIdentities::class)]
final class IdentityTest extends TestCase
{
	private const string ISSUER = 'https://id.example.com';
	private const string CLIENT = 'client-1';

	private static ?PrivateKey $key = null;

	#[Override]
	protected function tearDown(): void
	{
		Settings::unset(UserIdentities::SETTINGS, 'OZ_IDENTITY_ACCOUNTS');
		Settings::unset(UserIdentities::SETTINGS, 'OZ_IDENTITY_MATCHING');
		Settings::unset('oz.auth.verification', VerificationPolicy::SIGN_UP);
		Settings::unset('oz.auth.users', 'OZ_AUTH_USER_SIGN_UP_TYPES');

		parent::tearDown();
	}

	public function testClaimsAreReadUnderTheirOpenIdNames(): void
	{
		$claims = IdentityClaims::fromClaims('acme', [
			'iss'            => self::ISSUER,
			'sub'            => 1234,
			'email'          => 'ann@example.com',
			'email_verified' => 'true',
			'name'           => 'Ann Lee',
			'given_name'     => 'Ann',
			'picture'        => ['not' => 'a string'],
		]);

		self::assertSame('1234', $claims->subject);
		self::assertSame('ann@example.com', $claims->verifiedEmail());
		self::assertNull($claims->picture);
		self::assertSame([
			'iss'            => self::ISSUER,
			'sub'            => '1234',
			'email'          => 'ann@example.com',
			'email_verified' => true,
			'name'           => 'Ann Lee',
			'given_name'     => 'Ann',
		], $claims->toClaims());
		self::assertSame($claims->toClaims(), IdentityClaims::fromClaims('acme', $claims->toClaims())->toClaims());

		self::assertNull(IdentityClaims::fromClaims('acme', ['sub' => 'x', 'email' => 'a@b.c'])->verifiedEmail());
		self::assertNull(IdentityClaims::fromClaims('acme', ['sub' => 'x', 'email' => 'a@b.c', 'email_verified' => 'yes'])->verifiedEmail());
	}

	public function testClaimsWithNoSubjectAreRefused(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OZ_IDENTITY_REFUSED');

		IdentityClaims::fromClaims('acme', ['email' => 'ann@example.com']);
	}

	public function testClaimsAreCompletedOnlyByTheSameSubject(): void
	{
		$id = new IdentityClaims('acme', 'a', name: 'Ann');

		self::assertSame('a@example.com', $id->completedWith(new IdentityClaims('acme', 'a', 'a@example.com', true))->email);
		self::assertSame('Ann', $id->completedWith(new IdentityClaims('acme', 'a', name: 'Other'))->name);
		self::assertNull($id->completedWith(new IdentityClaims('acme', 'b', 'b@example.com', true))->email);
	}

	/**
	 * RFC 7636, appendix B: the S256 challenge of its verifier.
	 */
	public function testTheCodeChallengeIsRfc7636s(): void
	{
		$flow = new IdentityRequest(
			'acme',
			's',
			'n',
			'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk',
			'https://api.example.com/cb',
			IdentityIntent::SIGN_IN,
			'user',
			'/home',
			\time() + 60
		);

		self::assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', $flow->codeChallenge());
		self::assertSame($flow->toArray(), IdentityRequest::fromArray($flow->toArray())?->toArray());
		self::assertNull(IdentityRequest::fromArray(['intent' => 'other'] + $flow->toArray()));
		self::assertNull(IdentityRequest::fromArray(['expire_at' => 'soon'] + $flow->toArray()));
		self::assertNull(IdentityRequest::fromArray('a flow'));
	}

	public function testANewFlowDrawsItsSecrets(): void
	{
		$a = IdentityRequest::start('acme', 'https://api.example.com/cb', IdentityIntent::LINK, 'user', '/', 600);
		$b = IdentityRequest::start('acme', 'https://api.example.com/cb', IdentityIntent::LINK, 'user', '/', 600);

		self::assertSame(43, \strlen($a->code_verifier));
		self::assertNotSame($a->state, $b->state);
		self::assertNotSame($a->nonce, $a->state);
		self::assertFalse($a->isExpired());
	}

	public function testATokenAnswerNamingAnErrorIsRefused(): void
	{
		$tokens = IdentityTokens::fromArray(['access_token' => 'at', 'expires_in' => '3600', 'id_token' => 'it']);

		self::assertSame(['access_token' => 'at', 'token_type' => 'Bearer', 'expires_in' => 3600, 'id_token' => 'it'], $tokens->toArray());

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OZ_IDENTITY_PROVIDER_REFUSED');

		IdentityTokens::fromArray(['error' => 'invalid_grant', 'access_token' => 'at']);
	}

	/**
	 * Plain http only to a host the project allows (here `localhost` and `127.0.0.1`).
	 */
	#[DataProvider('provideOnlyHttpsOrAnAllowedHostIsCalledCases')]
	public function testOnlyHttpsOrAnAllowedHostIsCalled(string $url, bool $allowed): void
	{
		if (!$allowed) {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('OZ_IDENTITY_PROVIDER_URL_NOT_ALLOWED');
		}

		new IdentityHttp(new HttpClient(https_only: true, guard: new AddressGuard(['localhost', '127.0.0.1'])))
			->assertAllowedUrl($url);

		self::assertTrue($allowed);
	}

	/**
	 * @return iterable<string, array{string, bool}>
	 */
	public static function provideOnlyHttpsOrAnAllowedHostIsCalledCases(): iterable
	{
		yield 'https' => ['https://id.example.com/token', true];

		yield 'http to an allowed address' => ['http://127.0.0.1:8080/token', true];

		yield 'http to an allowed name' => ['http://localhost/token', true];

		yield 'http to this machine, not allowed' => ['http://[::1]/token', false];

		yield 'http elsewhere' => ['http://id.example.com/token', false];

		yield 'another scheme' => ['file:///etc/passwd', false];

		yield 'no host' => ['https:///token', false];
	}

	public function testAnIdTokenOfTheFlowGivesItsClaims(): void
	{
		$flow   = self::flow();
		$claims = self::provider()->identityOf(self::tokens(self::idToken($flow)), $flow);

		self::assertSame('acme', $claims->provider);
		self::assertSame('sub-1', $claims->subject);
		self::assertSame('ann@example.com', $claims->verifiedEmail());
	}

	/**
	 * @param array<string, mixed> $override
	 */
	#[DataProvider('provideAnIdTokenNotOfTheFlowIsRefusedCases')]
	public function testAnIdTokenNotOfTheFlowIsRefused(array $override, ?PrivateKey $signer): void
	{
		$flow = self::flow();

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OZ_IDENTITY_REFUSED');

		self::provider()->identityOf(self::tokens(self::idToken($flow, $override, $signer)), $flow);
	}

	/**
	 * @return iterable<string, array{array<string, mixed>, null|PrivateKey}>
	 */
	public static function provideAnIdTokenNotOfTheFlowIsRefusedCases(): iterable
	{
		yield 'another issuer' => [['iss' => 'https://evil.example.com'], null];

		yield 'another audience' => [['aud' => 'client-2'], null];

		yield 'several audiences, not given to this client' => [['aud' => [self::CLIENT, 'client-2'], 'azp' => 'client-2'], null];

		yield 'several audiences, no authorized party' => [['aud' => [self::CLIENT, 'client-2']], null];

		yield 'expired' => [['exp' => \time() - 3600], null];

		yield 'another nonce' => [['nonce' => 'another'], null];

		yield 'no nonce' => [['nonce' => null], null];

		yield 'signed by another key' => [[], PrivateKey::generate(PublicKey::ES256, 'k1')];
	}

	public function testATokenAnswerWithNoIdTokenIsRefused(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OZ_IDENTITY_REFUSED');

		self::provider()->identityOf(new IdentityTokens('at'), self::flow());
	}

	public function testTheAuthorizationRequestCarriesTheFlow(): void
	{
		$flow = self::flow();
		$url  = self::provider()->authorizeUrl($flow);

		\parse_str((string) \parse_url($url, \PHP_URL_QUERY), $query);

		self::assertStringStartsWith(self::ISSUER . '/authorize?', $url);
		self::assertSame('code', $query['response_type']);
		self::assertSame(self::CLIENT, $query['client_id']);
		self::assertSame($flow->state, $query['state']);
		self::assertSame($flow->nonce, $query['nonce']);
		self::assertSame($flow->codeChallenge(), $query['code_challenge']);
		self::assertSame('S256', $query['code_challenge_method']);
		self::assertSame('openid email profile', $query['scope']);
		self::assertSame('consent', $query['prompt']);
	}

	public function testAccountsAreLinkedOnlyByDefaultAndMadeOnlyForASignUpType(): void
	{
		self::assertSame(IdentityAccountMode::LINK, UserIdentities::accountMode('user'));
		self::assertSame(IdentityMatching::NEVER, UserIdentities::matching('user'));

		Settings::set(UserIdentities::SETTINGS, 'OZ_IDENTITY_ACCOUNTS', ['*' => 'create']);
		Settings::set('oz.auth.users', 'OZ_AUTH_USER_SIGN_UP_TYPES', ['user']);

		self::assertSame(IdentityAccountMode::CREATE, UserIdentities::accountMode('user'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('~"admin" may not create accounts~');

		UserIdentities::accountMode('admin');
	}

	public function testMatchingByEmailNeedsASignUpThatProvesTheEmailAlone(): void
	{
		Settings::set(UserIdentities::SETTINGS, 'OZ_IDENTITY_MATCHING', ['*' => 'ask', 'user' => 'verified_email']);
		Settings::set('oz.auth.verification', VerificationPolicy::SIGN_UP, [
			VerificationPolicy::ANY_USER_TYPE => [EmailOwnershipVerificationProvider::NAME],
		]);

		self::assertSame(IdentityMatching::VERIFIED_EMAIL, UserIdentities::matching('user'));
		self::assertSame(IdentityMatching::ASK, UserIdentities::matching('admin'));

		// The default sign-up proves an email address or a phone number: the email may be unproven.
		Settings::unset('oz.auth.verification', VerificationPolicy::SIGN_UP);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('~"user" may not match external identities by email address~');

		UserIdentities::matching('user');
	}

	public function testAPendingIdentityTokenIsOnlyGoodForItsAccount(): void
	{
		$claims = new IdentityClaims('acme', 'sub-1', 'ann@example.com', true);
		$owner  = $this->user('user', '1');
		$token  = UserIdentities::pendingToken($claims, $owner, 60);

		self::assertSame($claims->toClaims(), UserIdentities::readPendingToken($token, $this->user('user', '1'))?->toClaims());
		self::assertNull(UserIdentities::readPendingToken($token, $this->user('user', '2')), 'another account');
		self::assertNull(UserIdentities::readPendingToken($token, $this->user('admin', '1')), 'another type');
		self::assertNull(UserIdentities::readPendingToken(UserIdentities::pendingToken($claims, $owner, -1), $owner), 'expired');

		[$json, $mac] = \explode('.', $token);

		self::assertNull(UserIdentities::readPendingToken($json . 'x.' . $mac, $owner), 'changed');

		// Made out for another account, with the signature of the first: only the signature refuses it.
		$data           = (array) \json_decode((string) Base64Url::decode($json), true);
		$data['holder'] = AuthUsers::selector($this->user('user', '2'));
		$forged         = Base64Url::encode((string) \json_encode($data, \JSON_UNESCAPED_SLASHES)) . '.' . $mac;

		self::assertNull(UserIdentities::readPendingToken($forged, $this->user('user', '2')), 'forged');
		self::assertNull(UserIdentities::readPendingToken($json, $owner), 'unsigned');
	}

	private function user(string $type, string $id): AuthUserInterface
	{
		$user = self::createStub(AuthUserInterface::class);

		$user->method('getAuthUserType')->willReturn($type);
		$user->method('getAuthIdentifier')->willReturn($id);

		return $user;
	}

	private static function flow(): IdentityRequest
	{
		return IdentityRequest::start('acme', 'https://api.example.com/cb', IdentityIntent::SIGN_IN, 'user', '/', 600);
	}

	private static function tokens(string $id_token): IdentityTokens
	{
		return new IdentityTokens('at', id_token: $id_token);
	}

	/**
	 * @param array<string, mixed> $override
	 */
	private static function idToken(IdentityRequest $flow, array $override = [], ?PrivateKey $signer = null): string
	{
		$claims = \array_filter($override + [
			'iss'            => self::ISSUER,
			'aud'            => self::CLIENT,
			'sub'            => 'sub-1',
			'exp'            => \time() + 300,
			'iat'            => \time(),
			'nonce'          => $flow->nonce,
			'email'          => 'ann@example.com',
			'email_verified' => true,
			'name'           => 'Ann',
		], static fn ($value): bool => null !== $value);

		return Jwt::sign($claims, $signer ?? self::key());
	}

	private static function key(): PrivateKey
	{
		return self::$key ??= PrivateKey::generate(PublicKey::ES256, 'k1');
	}

	/**
	 * A provider whose discovery document and keys are given, not fetched.
	 */
	private static function provider(): OidcIdentityProvider
	{
		return TestOidcProvider::fromConfig('acme', [
			'issuer'           => self::ISSUER,
			'client_id'        => self::CLIENT,
			'authorize_params' => ['prompt' => 'consent'],
			'test_keys'        => JsonWebKeySet::of([['kid' => 'k1', 'key' => self::key()->publicKey()]]),
		]);
	}
}
