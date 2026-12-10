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
 * A CBOR decoder (RFC 8949) for what WebAuthn sends: an attestation object, and the COSE key in
 * the authenticator data.
 *
 * It reads definite-length items of the major types 0 to 5 and the simple values false, true and
 * null; a tag is read through to the item it tags. What WebAuthn never sends -- an indefinite
 * length, a float, a simple value other than those three -- is refused rather than guessed, as is
 * a map key that is not an integer or a text. A byte string is answered as a {@see CborBytes}, so it
 * is never mistaken for a text. Nesting is bounded: a document nested deeper than any WebAuthn
 * structure is refused before it exhausts the stack.
 */
final class Cbor
{
	/** Deeper than any WebAuthn structure, and far from any stack limit. */
	public const int MAX_DEPTH = 16;

	private int $offset = 0;

	private function __construct(private readonly string $bytes) {}

	/**
	 * Decodes a whole document: one item, and nothing after it.
	 */
	public static function decode(string $bytes): mixed
	{
		$reader = new self($bytes);
		$value  = $reader->item(0);

		if ($reader->offset !== \strlen($bytes)) {
			throw new RuntimeException('OZ_PASSKEY_CBOR_TRAILING_BYTES');
		}

		return $value;
	}

	/**
	 * Decodes the item at the start of the bytes, and says how many bytes it took: what a COSE key
	 * in authenticator data needs, followed as it may be by extensions.
	 *
	 * @return array{0: mixed, 1: int}
	 */
	public static function decodeFirst(string $bytes): array
	{
		$reader = new self($bytes);
		$value  = $reader->item(0);

		return [$value, $reader->offset];
	}

	private function item(int $depth): mixed
	{
		if ($depth > self::MAX_DEPTH) {
			throw new RuntimeException('OZ_PASSKEY_CBOR_TOO_DEEP');
		}

		$initial = $this->byte();
		$major   = $initial >> 5;
		$info    = $initial & 0x1F;

		if (7 === $major) {
			return match ($info) {
				20      => false,
				21      => true,
				22      => null,
				default => throw new RuntimeException('OZ_PASSKEY_CBOR_UNSUPPORTED'),
			};
		}

		$argument = $this->argument($info);

		switch ($major) {
			case 0:
				return $argument;

			case 1:
				return -1 - $argument;

			case 2:
				return new CborBytes($this->take($argument));

			case 3:
				$text = $this->take($argument);

				if (!\mb_check_encoding($text, 'UTF-8')) {
					throw new RuntimeException('OZ_PASSKEY_CBOR_INVALID_TEXT');
				}

				return $text;

			case 4:
				$list = [];

				for ($i = 0; $i < $argument; ++$i) {
					$list[] = $this->item($depth + 1);
				}

				return $list;

			case 5:
				$map = [];

				for ($i = 0; $i < $argument; ++$i) {
					$key = $this->item($depth + 1);

					if (!\is_int($key) && !\is_string($key)) {
						throw new RuntimeException('OZ_PASSKEY_CBOR_UNSUPPORTED');
					}

					if (\array_key_exists($key, $map)) {
						throw new RuntimeException('OZ_PASSKEY_CBOR_DUPLICATE_KEY');
					}

					$map[$key] = $this->item($depth + 1);
				}

				return $map;

			default:
				// 6: a tag, which WebAuthn does not use; read through to what it tags.
				return $this->item($depth + 1);
		}
	}

	/**
	 * The argument of an item's head: its value, its length or its count.
	 */
	private function argument(int $info): int
	{
		if ($info < 24) {
			return $info;
		}

		$size = match ($info) {
			24      => 1,
			25      => 2,
			26      => 4,
			27      => 8,
			default => throw new RuntimeException('OZ_PASSKEY_CBOR_UNSUPPORTED'),
		};

		$value = 0;

		foreach (\str_split($this->take($size)) as $char) {
			$value = ($value << 8) | \ord($char);
		}

		// An 8-byte argument past PHP's integer range wraps negative: no WebAuthn value is that big.
		if ($value < 0) {
			throw new RuntimeException('OZ_PASSKEY_CBOR_UNSUPPORTED');
		}

		return $value;
	}

	private function byte(): int
	{
		return \ord($this->take(1));
	}

	private function take(int $length): string
	{
		if ($length > \strlen($this->bytes) - $this->offset) {
			throw new RuntimeException('OZ_PASSKEY_CBOR_TRUNCATED');
		}

		$out = \substr($this->bytes, $this->offset, $length);

		$this->offset += $length;

		return $out;
	}
}
