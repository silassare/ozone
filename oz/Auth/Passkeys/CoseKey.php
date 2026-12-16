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

namespace OZONE\Core\Auth\Passkeys;

use OZONE\Core\Crypt\Jose\PublicKey;
use OZONE\Core\Exceptions\RuntimeException;
use Throwable;

/**
 * A credential's public key, as COSE writes it (RFC 9052, RFC 9053), turned into what OpenSSL
 * verifies with.
 *
 * Two algorithms, the ones every platform authenticator offers: ES256 (ECDSA on P-256 with SHA-256,
 * its signature DER-encoded as WebAuthn sends it) and RS256 (RSASSA-PKCS1-v1_5 with SHA-256). A key
 * of any other kind, curve or algorithm is refused when it is registered, so no credential is
 * kept that could not be checked later.
 */
final readonly class CoseKey
{
	/** ECDSA with SHA-256 on P-256. */
	public const int ALG_ES256 = -7;

	/** RSASSA-PKCS1-v1_5 with SHA-256. */
	public const int ALG_RS256 = -257;

	/** What a registration offers, in order of preference. */
	public const array ALGORITHMS = [self::ALG_ES256, self::ALG_RS256];

	private const int LABEL_KTY = 1;
	private const int LABEL_ALG = 3;
	private const int KTY_EC2   = 2;
	private const int KTY_RSA   = 3;
	private const int CRV_P256  = 1;

	private function __construct(public int $algorithm, public string $pem) {}

	/**
	 * Reads a COSE key from its CBOR bytes.
	 */
	public static function fromCbor(string $cbor): self
	{
		$map = Cbor::decode($cbor);

		if (!\is_array($map)) {
			throw new RuntimeException('OZ_PASSKEY_KEY_INVALID');
		}

		return self::fromMap($map);
	}

	/**
	 * Reads a COSE key from its decoded map.
	 *
	 * @param array<array-key, mixed> $map
	 */
	public static function fromMap(array $map): self
	{
		$kty = $map[self::LABEL_KTY] ?? null;
		$alg = $map[self::LABEL_ALG] ?? null;

		if (self::KTY_EC2 === $kty && self::ALG_ES256 === $alg) {
			$x = self::bytes($map, -2);
			$y = self::bytes($map, -3);

			if (self::CRV_P256 !== ($map[-1] ?? null) || 32 !== \strlen($x) || 32 !== \strlen($y)) {
				throw new RuntimeException('OZ_PASSKEY_KEY_INVALID');
			}

			return new self(self::ALG_ES256, PublicKey::p256($x, $y)->pem);
		}

		if (self::KTY_RSA === $kty && self::ALG_RS256 === $alg) {
			// 2048 bits at least, as every authenticator that offers RS256 makes them.
			try {
				$key = PublicKey::rsa(self::bytes($map, -1), self::bytes($map, -2));
			} catch (Throwable $t) {
				throw new RuntimeException('OZ_PASSKEY_KEY_INVALID', null, $t);
			}

			return new self(self::ALG_RS256, $key->pem);
		}

		throw new RuntimeException('OZ_PASSKEY_KEY_UNSUPPORTED');
	}

	/**
	 * Revives a key from what {@see self::toArray()} kept.
	 *
	 * @param array{alg: int, pem: string} $kept
	 */
	public static function fromArray(array $kept): self
	{
		if (!\in_array($kept['alg'], self::ALGORITHMS, true)) {
			throw new RuntimeException('OZ_PASSKEY_KEY_UNSUPPORTED');
		}

		return new self($kept['alg'], $kept['pem']);
	}

	/**
	 * @return array{alg: int, pem: string}
	 */
	public function toArray(): array
	{
		return ['alg' => $this->algorithm, 'pem' => $this->pem];
	}

	/**
	 * Whether a signature over data was made by this key's private half.
	 */
	public function verify(string $data, string $signature): bool
	{
		$key = \openssl_pkey_get_public($this->pem);

		if (false === $key) {
			return false;
		}

		return 1 === \openssl_verify($data, $signature, $key, \OPENSSL_ALGO_SHA256);
	}

	/**
	 * @param array<array-key, mixed> $map
	 */
	private static function bytes(array $map, int $label): string
	{
		$value = $map[$label] ?? null;

		if (!$value instanceof CborBytes) {
			throw new RuntimeException('OZ_PASSKEY_KEY_INVALID');
		}

		return $value->bytes;
	}
}
