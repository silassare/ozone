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

namespace OZONE\Core\Crypt\Jose;

use OZONE\Core\Crypt\Base64Url;
use OZONE\Core\Exceptions\RuntimeException;

/**
 * A public key that checks signatures, read from what a JSON web key (RFC 7517), a COSE key or a PEM
 * file writes, and written back as a JSON web key.
 *
 * Two algorithms (RFC 7518): ES256, ECDSA on P-256 with SHA-256, and RS256, RSASSA-PKCS1-v1_5 with
 * SHA-256, the RSA modulus 2048 bits at least. A key of any other kind, curve or size is refused, so
 * nothing is kept or trusted that could not be checked with.
 */
final readonly class PublicKey
{
	public const string ES256 = 'ES256';
	public const string RS256 = 'RS256';

	/** The algorithms a key may be of, and a token signed with. */
	public const array ALGORITHMS = [self::ES256, self::RS256];

	/** The size of a P-256 coordinate, and of each half of an ES256 signature, in bytes. */
	public const int P256_SIZE = 32;

	/** The smallest RSA modulus accepted, in bytes. */
	private const int RSA_MIN_BYTES = 256;

	/** The DER head of a P-256 public key's SubjectPublicKeyInfo, up to its uncompressed point. */
	private const string P256_SPKI_HEAD = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

	/** rsaEncryption's AlgorithmIdentifier, with its NULL parameters. */
	private const string RSA_ALGORITHM = '300d06092a864886f70d0101010500';

	/** The curve name OpenSSL gives P-256. */
	private const string P256_OPENSSL_NAME = 'prime256v1';

	private function __construct(public string $algorithm, public string $pem) {}

	/**
	 * A P-256 key from its two coordinates, 32 bytes each.
	 */
	public static function p256(string $x, string $y): self
	{
		if (self::P256_SIZE !== \strlen($x) || self::P256_SIZE !== \strlen($y)) {
			throw new RuntimeException('OZ_JOSE_KEY_INVALID');
		}

		return new self(self::ES256, Der::pem(\hex2bin(self::P256_SPKI_HEAD) . "\x04" . $x . $y));
	}

	/**
	 * An RSA key from its modulus and its exponent, unsigned big-endian.
	 */
	public static function rsa(string $n, string $e): self
	{
		if (\strlen(\ltrim($n, "\0")) < self::RSA_MIN_BYTES || '' === \ltrim($e, "\0")) {
			throw new RuntimeException('OZ_JOSE_KEY_INVALID');
		}

		$key = Der::encode(Der::TAG_SEQUENCE, Der::integer($n) . Der::integer($e));

		return new self(self::RS256, Der::pem(Der::encode(
			Der::TAG_SEQUENCE,
			\hex2bin(self::RSA_ALGORITHM) . Der::encode(Der::TAG_BIT_STRING, "\0" . $key)
		)));
	}

	/**
	 * A key from a JSON web key: `kty` EC on `crv` P-256, or RSA. An `alg` it names must be the
	 * key's, and a `use` it names must be `sig`.
	 *
	 * @param array<array-key, mixed> $jwk
	 */
	public static function fromJwk(array $jwk): self
	{
		$kty = $jwk['kty'] ?? null;

		if (isset($jwk['use']) && 'sig' !== $jwk['use']) {
			throw new RuntimeException('OZ_JOSE_KEY_UNSUPPORTED');
		}

		if ('EC' === $kty && 'P-256' === ($jwk['crv'] ?? null)) {
			$key = self::p256(self::member($jwk, 'x'), self::member($jwk, 'y'));
		} elseif ('RSA' === $kty) {
			$key = self::rsa(self::member($jwk, 'n'), self::member($jwk, 'e'));
		} else {
			throw new RuntimeException('OZ_JOSE_KEY_UNSUPPORTED');
		}

		if (isset($jwk['alg']) && $key->algorithm !== $jwk['alg']) {
			throw new RuntimeException('OZ_JOSE_KEY_UNSUPPORTED');
		}

		return $key;
	}

	/**
	 * A key from a PEM public key (SubjectPublicKeyInfo), its algorithm read from it.
	 */
	public static function fromPem(string $pem): self
	{
		$key = \openssl_pkey_get_public($pem);

		if (false === $key) {
			throw new RuntimeException('OZ_JOSE_KEY_INVALID');
		}

		return self::fromDetails(\openssl_pkey_get_details($key));
	}

	/**
	 * The public half of what `openssl_pkey_get_details()` answers for a key, public or private.
	 *
	 * @internal
	 *
	 * @param array<array-key, mixed>|false $details
	 */
	public static function fromDetails(array|false $details): self
	{
		if (false === $details) {
			throw new RuntimeException('OZ_JOSE_KEY_INVALID');
		}

		$type = $details['type'] ?? null;

		if (\OPENSSL_KEYTYPE_EC === $type) {
			$ec = (array) ($details['ec'] ?? []);

			if (self::P256_OPENSSL_NAME !== ($ec['curve_name'] ?? null)) {
				throw new RuntimeException('OZ_JOSE_KEY_UNSUPPORTED');
			}

			return self::p256(
				\str_pad((string) ($ec['x'] ?? ''), self::P256_SIZE, "\0", \STR_PAD_LEFT),
				\str_pad((string) ($ec['y'] ?? ''), self::P256_SIZE, "\0", \STR_PAD_LEFT)
			);
		}

		if (\OPENSSL_KEYTYPE_RSA === $type) {
			$rsa = (array) ($details['rsa'] ?? []);

			return self::rsa((string) ($rsa['n'] ?? ''), (string) ($rsa['e'] ?? ''));
		}

		throw new RuntimeException('OZ_JOSE_KEY_UNSUPPORTED');
	}

	/**
	 * The key as a JSON web key, with its `alg` and `use`, and a `kid` when one is given.
	 *
	 * @return array<string, string>
	 */
	public function toJwk(?string $kid = null): array
	{
		$key     = \openssl_pkey_get_public($this->pem);
		$details = false === $key ? false : \openssl_pkey_get_details($key);

		if (false === $details) {
			throw new RuntimeException('OZ_JOSE_KEY_INVALID');
		}

		if (self::ES256 === $this->algorithm) {
			$ec  = (array) ($details['ec'] ?? []);
			$jwk = [
				'kty' => 'EC',
				'crv' => 'P-256',
				'x'   => Base64Url::encode(\str_pad((string) ($ec['x'] ?? ''), self::P256_SIZE, "\0", \STR_PAD_LEFT)),
				'y'   => Base64Url::encode(\str_pad((string) ($ec['y'] ?? ''), self::P256_SIZE, "\0", \STR_PAD_LEFT)),
			];
		} else {
			$rsa = (array) ($details['rsa'] ?? []);
			$jwk = [
				'kty' => 'RSA',
				'n'   => Base64Url::encode(\ltrim((string) ($rsa['n'] ?? ''), "\0")),
				'e'   => Base64Url::encode(\ltrim((string) ($rsa['e'] ?? ''), "\0")),
			];
		}

		$jwk['alg'] = $this->algorithm;
		$jwk['use'] = 'sig';

		if (null !== $kid) {
			$jwk['kid'] = $kid;
		}

		return $jwk;
	}

	/**
	 * The key's JWK thumbprint (RFC 7638), base64url: a name for it that its holder and anyone
	 * holding its JSON web key compute alike, so a key published without a `kid` can be given one.
	 */
	public function thumbprint(): string
	{
		$jwk     = $this->toJwk();
		$members = 'EC' === $jwk['kty'] ? ['crv', 'kty', 'x', 'y'] : ['e', 'kty', 'n'];
		$kept    = [];

		foreach ($members as $member) {
			$kept[$member] = $jwk[$member];
		}

		return Base64Url::encode(\hash('sha256', \json_encode($kept, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR), true));
	}

	/**
	 * Whether a signature over data was made by this key's private half, the signature as OpenSSL
	 * checks it (DER for ECDSA).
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
	 * The bytes a member of a JSON web key holds, base64url.
	 *
	 * @param array<array-key, mixed> $jwk
	 */
	private static function member(array $jwk, string $name): string
	{
		$value = $jwk[$name] ?? null;
		$bytes = \is_string($value) ? Base64Url::decode($value) : null;

		if (null === $bytes || '' === $bytes) {
			throw new RuntimeException('OZ_JOSE_KEY_INVALID');
		}

		return $bytes;
	}
}
