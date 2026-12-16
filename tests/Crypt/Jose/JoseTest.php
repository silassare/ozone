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

namespace OZONE\Tests\Crypt\Jose;

use OZONE\Core\Crypt\Base64Url;
use OZONE\Core\Crypt\Jose\Der;
use OZONE\Core\Crypt\Jose\JsonWebKeySet;
use OZONE\Core\Crypt\Jose\Jwt;
use OZONE\Core\Crypt\Jose\PrivateKey;
use OZONE\Core\Crypt\Jose\PublicKey;
use OZONE\Core\Exceptions\RuntimeException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Class JoseTest.
 *
 * @internal
 */
#[CoversClass(Base64Url::class)]
#[CoversClass(Der::class)]
#[CoversClass(JsonWebKeySet::class)]
#[CoversClass(Jwt::class)]
#[CoversClass(PrivateKey::class)]
#[CoversClass(PublicKey::class)]
final class JoseTest extends TestCase
{
	/** @var array<string, PrivateKey> */
	private static array $keys = [];

	#[DataProvider('provideAlgorithm')]
	public function testATokenSignedIsVerifiedByItsKeyAndNoOther(string $algorithm): void
	{
		$key   = self::key($algorithm, 'k1');
		$token = Jwt::sign(['sub' => '42', 'exp' => \time() + 60], $key);
		$jwt   = Jwt::parse($token);

		self::assertSame($algorithm, $jwt->algorithm());
		self::assertSame('k1', $jwt->keyId());
		self::assertSame('42', $jwt->string('sub'));
		self::assertTrue($jwt->verify($key->publicKey()));
		self::assertFalse($jwt->verify(self::key($algorithm, 'k2')->publicKey()), 'another key of the algorithm');

		$other = PublicKey::ES256 === $algorithm ? PublicKey::RS256 : PublicKey::ES256;

		self::assertFalse($jwt->verify(self::key($other, 'k1')->publicKey()), 'a key of another algorithm');
	}

	#[DataProvider('provideAlgorithm')]
	public function testAKeyGoesToAJsonWebKeyAndBack(string $algorithm): void
	{
		$public = self::key($algorithm, 'k1')->publicKey();
		$jwk    = $public->toJwk('k1');

		self::assertSame($algorithm, $jwk['alg']);
		self::assertSame('sig', $jwk['use']);
		self::assertSame('k1', $jwk['kid']);
		self::assertSame($public->pem, PublicKey::fromJwk($jwk)->pem);
		self::assertSame($public->pem, PublicKey::fromPem($public->pem)->pem);

		$token = Jwt::sign(['exp' => \time() + 60], self::key($algorithm, 'k1'));

		self::assertTrue(Jwt::parse($token)->verifyWith(JsonWebKeySet::fromArray(['keys' => [$jwk]])));
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideAlgorithm(): iterable
	{
		yield 'ES256' => [PublicKey::ES256];

		yield 'RS256' => [PublicKey::RS256];
	}

	/**
	 * RFC 7638: the SHA-256 of the required members, in lexicographic order, without white space.
	 */
	public function testTheThumbprintIsTheOneRfc7638Defines(): void
	{
		$jwk     = self::key(PublicKey::ES256, null)->publicKey()->toJwk();
		$members = '{"crv":"P-256","kty":"EC","x":"' . $jwk['x'] . '","y":"' . $jwk['y'] . '"}';

		self::assertSame(
			Base64Url::encode(\hash('sha256', $members, true)),
			self::key(PublicKey::ES256, null)->publicKey()->thumbprint()
		);
	}

	public function testAPrivateKeyGoesToPemAndBack(): void
	{
		$key  = self::key(PublicKey::ES256, 'k1');
		$back = PrivateKey::fromPem($key->toPem(), 'k1');

		self::assertSame(PublicKey::ES256, $back->algorithm);
		self::assertTrue(Jwt::parse(Jwt::sign(['exp' => \time() + 60], $back))->verify($key->publicKey()));
	}

	#[DataProvider('provideATokenOfAnotherShapeOrAlgorithmIsRefusedCases')]
	public function testATokenOfAnotherShapeOrAlgorithmIsRefused(string $token): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OZ_JWT_INVALID');

		Jwt::parse($token);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function provideATokenOfAnotherShapeOrAlgorithmIsRefusedCases(): iterable
	{
		$head = static fn (array $header): string => Base64Url::encode((string) \json_encode($header));
		$body = Base64Url::encode('{"sub":"42"}');

		yield 'two parts' => [$head(['alg' => 'ES256']) . '.' . $body];

		yield 'alg none' => [$head(['alg' => 'none']) . '.' . $body . '.c2ln'];

		yield 'an HMAC' => [$head(['alg' => 'HS256']) . '.' . $body . '.c2ln'];

		yield 'no alg' => [$head(['typ' => 'JWT']) . '.' . $body . '.c2ln'];

		yield 'a critical extension' => [$head(['alg' => 'ES256', 'crit' => ['b64']]) . '.' . $body . '.c2ln'];

		yield 'no signature' => [$head(['alg' => 'ES256']) . '.' . $body . '.'];

		yield 'claims not an object' => [$head(['alg' => 'ES256']) . '.' . Base64Url::encode('[1]') . '.c2ln'];

		yield 'not base64url' => [$head(['alg' => 'ES256']) . '.' . $body . '.c2+n'];
	}

	public function testAChangedClaimBreaksTheSignature(): void
	{
		$key            = self::key(PublicKey::ES256, 'k1');
		[$h, , $s]      = \explode('.', Jwt::sign(['sub' => '42', 'exp' => \time() + 60], $key));
		$forged         = $h . '.' . Base64Url::encode('{"sub":"43","exp":' . (\time() + 60) . '}') . '.' . $s;

		self::assertFalse(Jwt::parse($forged)->verify($key->publicKey()));
	}

	public function testTheTimesOfATokenAreChecked(): void
	{
		$now = 1_000_000;
		$jwt = static fn (array $claims): Jwt => Jwt::parse(Jwt::sign($claims, self::key(PublicKey::ES256, 'k1')));

		self::assertTrue($jwt(['exp' => $now + 10])->isCurrent($now, 0));
		self::assertFalse($jwt(['exp' => $now])->isCurrent($now, 0), 'expired');
		self::assertTrue($jwt(['exp' => $now - 30])->isCurrent($now, 60), 'within the leeway');
		self::assertFalse($jwt([])->isCurrent($now, 60), 'no expiry');
		self::assertFalse($jwt(['exp' => (string) ($now + 10)])->isCurrent($now, 0), 'an expiry not a number');
		self::assertFalse($jwt(['exp' => $now + 600, 'nbf' => $now + 300])->isCurrent($now, 60), 'not valid yet');
		self::assertFalse($jwt(['exp' => $now + 600, 'iat' => $now + 300])->isCurrent($now, 60), 'issued later');
		self::assertSame(['a', 'b'], $jwt(['aud' => ['a', 'b', 3]])->audiences());
		self::assertSame(['a'], $jwt(['aud' => 'a'])->audiences());
	}

	public function testAKeySetLeavesOutWhatItCannotCheckWithAndNeverGuessesAKey(): void
	{
		$a = self::key(PublicKey::ES256, 'a')->publicKey();
		$b = self::key(PublicKey::ES256, 'b')->publicKey();

		$set = JsonWebKeySet::fromArray(['keys' => [
			$a->toJwk('a'),
			['use' => 'enc'] + $b->toJwk('enc'),
			['kty' => 'oct', 'k' => 'c2VjcmV0', 'kid' => 'hmac'],
			['kty' => 'EC', 'crv' => 'P-384', 'x' => 'AA', 'y' => 'AA', 'kid' => 'p384'],
			'not a key',
		]]);

		self::assertSame([$a->toJwk('a')], $set->toArray()['keys']);
		self::assertSame($a->pem, $set->find('a', PublicKey::ES256)?->pem);
		self::assertNull($set->find('a', PublicKey::RS256), 'another algorithm');
		self::assertNull($set->find('enc', PublicKey::ES256), 'an encryption key');
		self::assertSame($a->pem, $set->find(null, PublicKey::ES256)?->pem, 'the only key of the algorithm');

		$two = JsonWebKeySet::fromArray(['keys' => [$a->toJwk('a'), $b->toJwk('b')]]);

		self::assertNull($two->find(null, PublicKey::ES256), 'one of two is never picked');
	}

	public function testAnRsaKeyUnder2048BitsIsRefused(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OZ_JOSE_KEY_INVALID');

		PublicKey::rsa(\str_repeat("\xFF", 255), "\x01\x00\x01");
	}

	/**
	 * Halves whose first bit is set get a leading zero in DER, and short halves are padded back.
	 */
	public function testAnEcdsaSignatureGoesFromRawToDerAndBack(): void
	{
		foreach ([\str_repeat("\xFF", 64), "\x00\x00" . \str_repeat("\x01", 30) . \str_repeat("\x80", 32)] as $raw) {
			$der = Der::signatureFromRaw($raw, 32);

			self::assertNotNull($der);
			self::assertSame($raw, Der::signatureToRaw($der, 32));
		}

		self::assertNull(Der::signatureFromRaw(\str_repeat("\x01", 63), 32));
		self::assertNull(Der::signatureToRaw("\x30\x05\x02\x01\x01\x02\x01", 32), 'cut short');
		self::assertNull(Der::signatureToRaw("\x30\x06\x02\x01\x01\x02\x01\x01\x00", 32), 'trailing bytes');
	}

	public function testBase64UrlRefusesWhatItIsNot(): void
	{
		self::assertSame("\xFB\xFF", Base64Url::decode('-_8'));
		self::assertSame('-_8', Base64Url::encode("\xFB\xFF"));
		self::assertNull(Base64Url::decode('+/8'));
		self::assertNull(Base64Url::decode('a b'));
	}

	private static function key(string $algorithm, ?string $id): PrivateKey
	{
		$name = $algorithm . ':' . ($id ?? '');

		return self::$keys[$name] ??= PrivateKey::generate($algorithm, $id);
	}
}
