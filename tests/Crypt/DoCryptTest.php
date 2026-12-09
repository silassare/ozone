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

namespace OZONE\Tests\Crypt;

use OZONE\Core\Crypt\DoCrypt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Class DoCryptTest.
 *
 * @internal
 */
#[CoversClass(DoCrypt::class)]
final class DoCryptTest extends TestCase
{
	public function testEncryptAndDecryptRoundtrip(): void
	{
		$crypt      = new DoCrypt();
		$message    = 'Hello, OZone!';
		$passPhrase = 'super-secret-passphrase';

		$encrypted = $crypt->encrypt($message, $passPhrase);
		self::assertNotFalse($encrypted);
		self::assertNotSame($message, $encrypted);

		$decrypted = $crypt->decrypt($encrypted, $passPhrase);
		self::assertSame($message, $decrypted);
	}

	public function testDecryptWithWrongPassphraseIsRefused(): void
	{
		$crypt     = new DoCrypt();
		$encrypted = $crypt->encrypt('Secret message', 'correct-key');

		self::assertFalse($crypt->decrypt((string) $encrypted, 'wrong-key'));
	}

	/**
	 * Every byte of a message is covered: one bit flipped anywhere -- in the IV, the ciphertext or
	 * the tag -- and the message is refused, never decrypted into something else. Unauthenticated
	 * CBC turned a bit flipped in the IV into the same bit flipped in the first block of plaintext.
	 */
	public function testAnAlteredMessageIsRefused(): void
	{
		$crypt = new DoCrypt();
		$raw   = (string) \base64_decode((string) $crypt->encrypt('{"amount":100,"to":"alice"}', 'key'), true);

		for ($i = 0, $n = \strlen($raw); $i < $n; ++$i) {
			$altered     = $raw;
			$altered[$i] = \chr(\ord($altered[$i]) ^ 0x01);

			self::assertFalse($crypt->decrypt(\base64_encode($altered), 'key'), \sprintf('byte %d flipped', $i));
		}

		self::assertFalse($crypt->decrypt(\base64_encode(\substr($raw, 0, -1)), 'key'), 'cut short');
		self::assertFalse($crypt->decrypt(\base64_encode($raw . 'x'), 'key'), 'made longer');
		self::assertFalse($crypt->decrypt('', 'key'), 'empty');
	}

	/**
	 * A message made with one cypher is not read with another, even under the same pass phrase.
	 */
	public function testAMessageIsReadOnlyWithItsOwnCypher(): void
	{
		$encrypted = (string) new DoCrypt('aes-256-cbc')->encrypt('message', 'key');

		self::assertFalse(new DoCrypt('aes-256-ctr')->decrypt($encrypted, 'key'));
	}

	public function testEncryptEmptyString(): void
	{
		$crypt      = new DoCrypt();
		$passPhrase = 'passphrase';

		$encrypted = $crypt->encrypt('', $passPhrase);
		$decrypted = $crypt->decrypt((string) $encrypted, $passPhrase);

		self::assertSame('', $decrypted);
	}

	public function testUnsupportedCypherThrowsRuntimeException(): void
	{
		$this->expectException(RuntimeException::class);
		new DoCrypt('invalid-cipher-xyz');
	}

	public function testDefaultCypherIsAes256Cbc(): void
	{
		$crypt = new DoCrypt();
		// Verify that the default cipher works by doing a roundtrip
		$msg = 'roundtrip with default cipher';
		$enc = $crypt->encrypt($msg, 'key');
		self::assertSame($msg, $crypt->decrypt((string) $enc, 'key'));
	}

	public function testEncryptProducesDifferentCiphertextForSameInput(): void
	{
		// A random IV is generated per call, so identical inputs produce different ciphertexts.
		$crypt = new DoCrypt();
		$enc1  = $crypt->encrypt('same', 'key');
		$enc2  = $crypt->encrypt('same', 'key');
		self::assertNotFalse($enc1);
		self::assertNotFalse($enc2);
		self::assertNotSame($enc1, $enc2);
	}
}
