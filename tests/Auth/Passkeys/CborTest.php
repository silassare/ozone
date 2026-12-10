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

use OZONE\Core\Auth\Passkeys\Cbor;
use OZONE\Core\Auth\Passkeys\CborBytes;
use OZONE\Core\Exceptions\RuntimeException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The decoder against RFC 8949's own examples (Appendix A), the ones of the types WebAuthn sends,
 * and what it must refuse.
 *
 * @internal
 */
#[CoversClass(Cbor::class)]
final class CborTest extends TestCase
{
	/**
	 * @return iterable<string, array{0: string, 1: mixed}>
	 */
	public static function rfcExamples(): iterable
	{
		yield '0' => ['00', 0];

		yield '23' => ['17', 23];

		yield '24' => ['1818', 24];

		yield '1000' => ['1903e8', 1000];

		yield '1000000' => ['1a000f4240', 1000000];

		yield '1000000000000' => ['1b000000e8d4a51000', 1000000000000];

		yield '-1' => ['20', -1];

		yield '-100' => ['3863', -100];

		yield '-1000' => ['3903e7', -1000];

		yield 'false' => ['f4', false];

		yield 'true' => ['f5', true];

		yield 'null' => ['f6', null];

		yield 'empty bytes' => ['40', new CborBytes('')];

		yield 'bytes' => ['4401020304', new CborBytes("\x01\x02\x03\x04")];

		yield 'empty text' => ['60', ''];

		yield 'a' => ['6161', 'a'];

		yield 'IETF' => ['6449455446', 'IETF'];

		yield 'quote and backslash' => ['62225c', '"\\'];

		yield 'u-umlaut' => ['62c3bc', "\u{00fc}"];

		yield 'empty list' => ['80', []];

		yield '[1, 2, 3]' => ['83010203', [1, 2, 3]];

		yield '[1, [2, 3], [4, 5]]' => ['8301820203820405', [1, [2, 3], [4, 5]]];

		yield 'empty map' => ['a0', []];

		yield '{1: 2, 3: 4}' => ['a201020304', [1 => 2, 3 => 4]];

		yield '{"a": 1, "b": [2, 3]}' => ['a26161016162820203', ['a' => 1, 'b' => [2, 3]]];

		yield 'tag 0, read through' => ['c074323031332d30332d32315432303a30343a30305a', '2013-03-21T20:04:00Z'];
	}

	#[DataProvider('rfcExamples')]
	public function testDecodesTheRfcExamples(string $hex, mixed $expected): void
	{
		self::assertEquals($expected, Cbor::decode(\hex2bin($hex)));
	}

	/**
	 * @return iterable<string, array{0: string, 1: string}>
	 */
	public static function refused(): iterable
	{
		// RFC 8949 Appendix A, of kinds WebAuthn never sends.
		yield 'indefinite bytes' => ['5f42010243030405ff', 'OZ_PASSKEY_CBOR_UNSUPPORTED'];

		yield 'half float' => ['f97c00', 'OZ_PASSKEY_CBOR_UNSUPPORTED'];

		yield 'simple value 16' => ['f0', 'OZ_PASSKEY_CBOR_UNSUPPORTED'];

		yield 'past PHP integers' => ['1bffffffffffffffff', 'OZ_PASSKEY_CBOR_UNSUPPORTED'];

		yield 'a list as a map key' => ['a18001', 'OZ_PASSKEY_CBOR_UNSUPPORTED'];

		yield 'truncated head' => ['1903', 'OZ_PASSKEY_CBOR_TRUNCATED'];

		yield 'truncated bytes' => ['4401', 'OZ_PASSKEY_CBOR_TRUNCATED'];

		yield 'trailing byte' => ['0000', 'OZ_PASSKEY_CBOR_TRAILING_BYTES'];

		yield 'a key twice' => ['a201020103', 'OZ_PASSKEY_CBOR_DUPLICATE_KEY'];

		yield 'not UTF-8' => ['61ff', 'OZ_PASSKEY_CBOR_INVALID_TEXT'];

		yield 'nested past the bound' => [\str_repeat('81', Cbor::MAX_DEPTH + 1) . '00', 'OZ_PASSKEY_CBOR_TOO_DEEP'];
	}

	#[DataProvider('refused')]
	public function testRefuses(string $hex, string $error): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage($error);

		Cbor::decode(\hex2bin($hex));
	}

	public function testNestingUpToTheBoundIsRead(): void
	{
		$value = Cbor::decode(\hex2bin(\str_repeat('81', Cbor::MAX_DEPTH) . '00'));

		for ($i = 0; $i < Cbor::MAX_DEPTH; ++$i) {
			self::assertIsArray($value);
			$value = $value[0];
		}

		self::assertSame(0, $value);
	}

	public function testDecodeFirstSaysWhereTheItemEnds(): void
	{
		[$value, $used] = Cbor::decodeFirst(\hex2bin('83010203' . 'a0'));

		self::assertSame([1, 2, 3], $value);
		self::assertSame(4, $used);
	}
}
