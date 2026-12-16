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

/**
 * The few DER encodings a public key and an ECDSA signature need, and the move between the two forms
 * of an ECDSA signature: DER, as OpenSSL makes and checks it, and the fixed-length `r || s` a JSON
 * web signature carries (RFC 7518, section 3.4).
 *
 * @internal
 */
final class Der
{
	public const int TAG_INTEGER    = 0x02;
	public const int TAG_BIT_STRING = 0x03;
	public const int TAG_SEQUENCE   = 0x30;

	/**
	 * A DER INTEGER of an unsigned big-endian number: its leading zeros dropped, one put back where
	 * the first bit would make it negative.
	 */
	public static function integer(string $unsigned): string
	{
		$value = \ltrim($unsigned, "\0");

		if ('' === $value || \ord($value[0]) > 0x7F) {
			$value = "\0" . $value;
		}

		return self::encode(self::TAG_INTEGER, $value);
	}

	public static function encode(int $tag, string $content): string
	{
		$length = \strlen($content);

		if ($length < 0x80) {
			return \chr($tag) . \chr($length) . $content;
		}

		$bytes = \ltrim(\pack('N', $length), "\0");

		return \chr($tag) . \chr(0x80 | \strlen($bytes)) . $bytes . $content;
	}

	public static function pem(string $der, string $label = 'PUBLIC KEY'): string
	{
		$body = \chunk_split(\base64_encode($der), 64, "\n");

		return "-----BEGIN {$label}-----\n" . $body . "-----END {$label}-----\n";
	}

	/**
	 * An ECDSA signature `r || s`, each half `$size` bytes, as the DER SEQUENCE OpenSSL checks; null
	 * when it is not that long.
	 */
	public static function signatureFromRaw(string $raw, int $size): ?string
	{
		if (2 * $size !== \strlen($raw)) {
			return null;
		}

		return self::encode(
			self::TAG_SEQUENCE,
			self::integer(\substr($raw, 0, $size)) . self::integer(\substr($raw, $size))
		);
	}

	/**
	 * An ECDSA signature as OpenSSL makes it, a DER SEQUENCE of two INTEGERs, as `r || s`, each half
	 * left-padded to `$size` bytes; null when it is not one, or a half is longer.
	 */
	public static function signatureToRaw(string $der, int $size): ?string
	{
		$sequence = self::read($der, 0, self::TAG_SEQUENCE);

		if (null === $sequence || $sequence['end'] !== \strlen($der)) {
			return null;
		}

		$r = self::read($der, $sequence['start'], self::TAG_INTEGER);
		$s = null === $r ? null : self::read($der, $r['end'], self::TAG_INTEGER);

		if (null === $r || null === $s || $s['end'] !== $sequence['end']) {
			return null;
		}

		$raw = '';

		foreach ([$r, $s] as $integer) {
			$value = \ltrim(\substr($der, $integer['start'], $integer['end'] - $integer['start']), "\0");

			if (\strlen($value) > $size) {
				return null;
			}

			$raw .= \str_pad($value, $size, "\0", \STR_PAD_LEFT);
		}

		return $raw;
	}

	/**
	 * Reads the head of an element of a given tag at an offset: where its content starts and where
	 * the element ends; null when it is not there, or runs past the bytes.
	 *
	 * @return null|array{start: int, end: int}
	 */
	private static function read(string $der, int $offset, int $tag): ?array
	{
		$total = \strlen($der);

		if ($offset + 2 > $total || \ord($der[$offset]) !== $tag) {
			return null;
		}

		$length = \ord($der[$offset + 1]);
		$start  = $offset + 2;

		if ($length >= 0x80) {
			$count = $length & 0x7F;

			if (0 === $count || $count > 2 || $start + $count > $total) {
				return null;
			}

			$length = 0;

			for ($i = 0; $i < $count; ++$i) {
				$length = ($length << 8) | \ord($der[$start + $i]);
			}

			$start += $count;
		}

		$end = $start + $length;

		return $end > $total ? null : ['start' => $start, 'end' => $end];
	}
}
