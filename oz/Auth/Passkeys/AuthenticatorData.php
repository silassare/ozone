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
 * Authenticator data (WebAuthn, "Authenticator Data"): the hash of the relying party's id, the
 * flags, the signature counter and, when a credential is made, the credential's id and public key.
 */
final readonly class AuthenticatorData
{
	/** The user was present. */
	public const int FLAG_UP = 0x01;

	/** The user was verified: a PIN, a fingerprint, a face. */
	public const int FLAG_UV = 0x04;

	/** Attested credential data follows. */
	public const int FLAG_AT = 0x40;

	/** Extensions follow. */
	public const int FLAG_ED = 0x80;

	private function __construct(
		public string $rp_id_hash,
		public int $flags,
		public int $sign_count,
		public ?string $credential_id,
		public ?CoseKey $public_key,
	) {}

	public static function parse(string $bytes): self
	{
		if (\strlen($bytes) < 37) {
			throw new RuntimeException('OZ_PASSKEY_DATA_INVALID');
		}

		$rp_id_hash = \substr($bytes, 0, 32);
		$flags      = \ord($bytes[32]);
		/** @var array{1: int} $count */
		$count      = \unpack('N', \substr($bytes, 33, 4));
		$rest       = \substr($bytes, 37);

		$credential_id = null;
		$public_key    = null;

		if ($flags & self::FLAG_AT) {
			if (\strlen($rest) < 18) {
				throw new RuntimeException('OZ_PASSKEY_DATA_INVALID');
			}

			/** @var array{1: int} $length */
			$length = \unpack('n', \substr($rest, 16, 2));

			$credential_id = \substr($rest, 18, $length[1]);

			if (\strlen($credential_id) !== $length[1] || 0 === $length[1]) {
				throw new RuntimeException('OZ_PASSKEY_DATA_INVALID');
			}

			[$map, $used] = Cbor::decodeFirst(\substr($rest, 18 + $length[1]));

			if (!\is_array($map)) {
				throw new RuntimeException('OZ_PASSKEY_KEY_INVALID');
			}

			$public_key = CoseKey::fromMap($map);
			$rest       = \substr($rest, 18 + $length[1] + $used);
		}

		if ($flags & self::FLAG_ED) {
			// Extensions: one CBOR map, which nothing here reads, and nothing after it.
			Cbor::decode($rest);
		} elseif ('' !== $rest) {
			throw new RuntimeException('OZ_PASSKEY_DATA_INVALID');
		}

		return new self($rp_id_hash, $flags, $count[1], $credential_id, $public_key);
	}

	public function userPresent(): bool
	{
		return 0 !== ($this->flags & self::FLAG_UP);
	}

	public function userVerified(): bool
	{
		return 0 !== ($this->flags & self::FLAG_UV);
	}
}
