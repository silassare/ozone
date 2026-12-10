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

use OZONE\Core\Exceptions\RuntimeException;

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

	/** The DER head of a P-256 public key's SubjectPublicKeyInfo, up to its uncompressed point. */
	private const string P256_SPKI_HEAD = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

	/** rsaEncryption's AlgorithmIdentifier, with its NULL parameters. */
	private const string RSA_ALGORITHM = '300d06092a864886f70d0101010500';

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

			return new self(self::ALG_ES256, self::pem(\hex2bin(self::P256_SPKI_HEAD) . "\x04" . $x . $y));
		}

		if (self::KTY_RSA === $kty && self::ALG_RS256 === $alg) {
			$n = self::bytes($map, -1);
			$e = self::bytes($map, -2);

			// 2048 bits at least, as every authenticator that offers RS256 makes them.
			if (\strlen(\ltrim($n, "\0")) < 256 || '' === \ltrim($e, "\0")) {
				throw new RuntimeException('OZ_PASSKEY_KEY_INVALID');
			}

			$key = self::der(0x30, self::integer($n) . self::integer($e));

			return new self(
				self::ALG_RS256,
				self::pem(self::der(0x30, \hex2bin(self::RSA_ALGORITHM) . self::der(0x03, "\0" . $key)))
			);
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

	/**
	 * A DER INTEGER of an unsigned big-endian number: its leading zeros dropped, one put back where
	 * the first bit would make it negative.
	 */
	private static function integer(string $unsigned): string
	{
		$value = \ltrim($unsigned, "\0");

		if ('' === $value || \ord($value[0]) > 0x7F) {
			$value = "\0" . $value;
		}

		return self::der(0x02, $value);
	}

	private static function der(int $tag, string $content): string
	{
		$length = \strlen($content);

		if ($length < 0x80) {
			return \chr($tag) . \chr($length) . $content;
		}

		$bytes = \ltrim(\pack('N', $length), "\0");

		return \chr($tag) . \chr(0x80 | \strlen($bytes)) . $bytes . $content;
	}

	private static function pem(string $der): string
	{
		$body = \chunk_split(\base64_encode($der), 64, "\n");

		return "-----BEGIN PUBLIC KEY-----\n" . $body . "-----END PUBLIC KEY-----\n";
	}
}
