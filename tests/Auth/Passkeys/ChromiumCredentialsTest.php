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

namespace OZONE\Tests\Auth\Passkeys;

use OZONE\Core\Auth\Passkeys\AuthenticatorData;
use OZONE\Core\Auth\Passkeys\Cbor;
use OZONE\Core\Auth\Passkeys\CborBytes;
use OZONE\Core\Auth\Passkeys\CoseKey;
use OZONE\Core\Auth\Passkeys\PasskeyCeremony;
use OZONE\Core\Exceptions\RuntimeException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reads what a real authenticator wrote: Chromium's virtual authenticator, asked to make a passkey
 * and then to sign in with it (`fixtures/chromium-virtual-authenticator.json`, made by
 * `fixtures/capture.mjs`). The credential it made is found in its attestation, its public key read
 * from COSE, and the signature it made with it at sign-in checked with that key.
 *
 * @internal
 */
#[CoversClass(AuthenticatorData::class)]
#[CoversClass(CoseKey::class)]
final class ChromiumCredentialsTest extends TestCase
{
	/**
	 * @return iterable<string, array{0: array<string, mixed>}>
	 */
	public static function cases(): iterable
	{
		/** @var array{rpId: string, origin: string, cases: array<string, array<string, mixed>>} $all */
		$file = __DIR__ . '/fixtures/chromium-virtual-authenticator.json';
		$all  = \json_decode((string) \file_get_contents($file), true);

		foreach ($all['cases'] as $name => $case) {
			yield $name => [['rp_id' => $all['rpId'], 'origin' => $all['origin']] + $case];
		}
	}

	/**
	 * @param array<string, mixed> $case
	 */
	#[DataProvider('cases')]
	public function testTheRegistrationIsRead(array $case): void
	{
		$rp_id = $case['rp_id'];

		$attestation = Cbor::decode(PasskeyCeremony::decode($case['create']['attestationObject']));

		self::assertIsArray($attestation);
		self::assertSame('none', $attestation['fmt']);
		self::assertInstanceOf(CborBytes::class, $attestation['authData']);

		$data = AuthenticatorData::parse($attestation['authData']->bytes);

		self::assertSame(\hash('sha256', $rp_id, true), $data->rp_id_hash);
		self::assertTrue($data->userPresent());
		self::assertTrue($data->userVerified());
		self::assertSame($case['create']['id'], PasskeyCeremony::encode((string) $data->credential_id));
		self::assertSame($case['alg'], $data->public_key?->algorithm);

		$client = \json_decode(PasskeyCeremony::decode($case['create']['clientDataJSON']), true);

		self::assertSame('webauthn.create', $client['type']);
		self::assertSame($case['create']['challenge'], $client['challenge']);
		self::assertSame($case['origin'], $client['origin']);
	}

	/**
	 * @param array<string, mixed> $case
	 */
	#[DataProvider('cases')]
	public function testTheSignInIsSignedByTheKeyItMade(array $case): void
	{
		$rp_id = $case['rp_id'];

		$key = self::madeKey($case);

		// What is kept is what the sign-in is checked with.
		$key = CoseKey::fromArray($key->toArray());

		$raw         = PasskeyCeremony::decode($case['get']['authenticatorData']);
		$client_json = PasskeyCeremony::decode($case['get']['clientDataJSON']);
		$signature   = PasskeyCeremony::decode($case['get']['signature']);

		$data = AuthenticatorData::parse($raw);

		self::assertSame(\hash('sha256', $rp_id, true), $data->rp_id_hash);
		self::assertTrue($data->userVerified());
		self::assertNull($data->credential_id);

		self::assertTrue($key->verify($raw . \hash('sha256', $client_json, true), $signature));
	}

	/**
	 * @param array<string, mixed> $case
	 */
	#[DataProvider('cases')]
	public function testAnythingChangedBreaksTheSignature(array $case): void
	{
		$key         = self::madeKey($case);
		$raw         = PasskeyCeremony::decode($case['get']['authenticatorData']);
		$client_json = PasskeyCeremony::decode($case['get']['clientDataJSON']);
		$signature   = PasskeyCeremony::decode($case['get']['signature']);

		// Another challenge answered with the same signature.
		$other = \str_replace($case['get']['challenge'], $case['create']['challenge'], $client_json);

		self::assertNotSame($client_json, $other);
		self::assertFalse($key->verify($raw . \hash('sha256', $other, true), $signature));

		// The flags changed: a user said verified who was not.
		$raw[32] = \chr(\ord($raw[32]) ^ AuthenticatorData::FLAG_UV);

		self::assertFalse($key->verify($raw . \hash('sha256', $client_json, true), $signature));
	}

	public function testAnotherKindOfKeyIsRefused(): void
	{
		// An Ed25519 key (kty OKP, alg EdDSA, crv Ed25519), RFC 9053 section 7.2.
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OZ_PASSKEY_KEY_UNSUPPORTED');

		CoseKey::fromMap([1 => 1, 3 => -8, -1 => 6, -2 => new CborBytes(\str_repeat("\x01", 32))]);
	}

	public function testAnEs256KeyOnAnotherCurveIsRefused(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OZ_PASSKEY_KEY_INVALID');

		CoseKey::fromMap([
			1  => 2,
			3  => -7,
			-1 => 2,
			-2 => new CborBytes(\str_repeat("\x01", 32)),
			-3 => new CborBytes(\str_repeat("\x02", 32)),
		]);
	}

	public function testShortAuthenticatorDataIsRefused(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OZ_PASSKEY_DATA_INVALID');

		AuthenticatorData::parse(\str_repeat("\0", 36));
	}

	/**
	 * @param array<string, mixed> $case
	 */
	private static function madeKey(array $case): CoseKey
	{
		$attestation = Cbor::decode(PasskeyCeremony::decode($case['create']['attestationObject']));

		self::assertIsArray($attestation);
		self::assertInstanceOf(CborBytes::class, $attestation['authData']);

		$key = AuthenticatorData::parse($attestation['authData']->bytes)->public_key;

		self::assertNotNull($key);

		return $key;
	}
}
