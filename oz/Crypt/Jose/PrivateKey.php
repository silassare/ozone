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

use OpenSSLAsymmetricKey;
use OZONE\Core\Exceptions\RuntimeException;
use SensitiveParameter;

/**
 * A private key that signs, of one of {@see PublicKey::ALGORITHMS}, with the id a token signed with it
 * names it by (`kid`).
 */
final readonly class PrivateKey
{
	private function __construct(
		public string $algorithm,
		public ?string $id,
		private OpenSSLAsymmetricKey $key,
	) {}

	/**
	 * A key from a PEM private key (PKCS #8 or the traditional forms OpenSSL reads), its algorithm
	 * read from it.
	 */
	public static function fromPem(#[SensitiveParameter] string $pem, ?string $id = null): self
	{
		$key = \openssl_pkey_get_private($pem);

		if (false === $key) {
			throw new RuntimeException('OZ_JOSE_KEY_INVALID');
		}

		return new self(PublicKey::fromDetails(\openssl_pkey_get_details($key))->algorithm, $id, $key);
	}

	/**
	 * A new key of an algorithm: P-256 for ES256, 2048 bits for RS256.
	 */
	public static function generate(string $algorithm, ?string $id = null): self
	{
		$options = match ($algorithm) {
			PublicKey::ES256 => ['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'],
			PublicKey::RS256 => ['private_key_type' => \OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048],
			default          => throw new RuntimeException('OZ_JOSE_KEY_UNSUPPORTED', ['_algorithm' => $algorithm]),
		};

		$key = \openssl_pkey_new($options);

		if (false === $key) {
			throw new RuntimeException('OZ_JOSE_KEY_INVALID', ['_reason' => (string) \openssl_error_string()]);
		}

		return new self($algorithm, $id, $key);
	}

	/**
	 * The key as PEM (PKCS #8), to be kept where secrets are.
	 */
	public function toPem(): string
	{
		if (!\openssl_pkey_export($this->key, $pem)) {
			throw new RuntimeException('OZ_JOSE_KEY_INVALID');
		}

		return $pem;
	}

	public function publicKey(): PublicKey
	{
		return PublicKey::fromDetails(\openssl_pkey_get_details($this->key));
	}

	/**
	 * Signs data, the signature as OpenSSL makes it (DER for ECDSA).
	 */
	public function sign(string $data): string
	{
		if (!\openssl_sign($data, $signature, $this->key, \OPENSSL_ALGO_SHA256)) {
			throw new RuntimeException('OZ_JOSE_KEY_INVALID', ['_reason' => (string) \openssl_error_string()]);
		}

		return $signature;
	}
}
