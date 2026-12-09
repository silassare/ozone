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

namespace OZONE\Core\Crypt;

use Override;
use OZONE\Core\Crypt\Interfaces\CryptInterface;
use RuntimeException;
use SensitiveParameter;

/**
 * Symmetric encryption under a pass phrase, authenticated: encrypt-then-MAC, the IV and the
 * ciphertext followed by an HMAC-SHA256 tag, so a message that was altered, cut or made under
 * another pass phrase is refused (`false`) rather than decrypted into something else.
 *
 * Written as base64 of `iv . ciphertext . tag`.
 */
class DoCrypt implements CryptInterface
{
	/** The length of the tag that ends every message, in bytes. */
	public const int MAC_LENGTH = 32;

	protected string $cypher;

	/**
	 * DoCrypt constructor.
	 */
	public function __construct(string $cypher = 'aes-256-cbc')
	{
		$cypher = \strtolower($cypher);

		if (!\in_array($cypher, \openssl_get_cipher_methods(), true)) {
			throw new RuntimeException('Unsupported cypher method: ' . $cypher);
		}

		$this->cypher = $cypher;
	}

	#[Override]
	public function encrypt(string $message, #[SensitiveParameter] string $pass_phrase): false|string
	{
		$iv_len = \openssl_cipher_iv_length($this->cypher);

		if (false === $iv_len) {
			return false;
		}

		$iv        = $iv_len > 0 ? \random_bytes($iv_len) : '';
		$encrypted = \openssl_encrypt($message, $this->cypher, self::key('enc', $pass_phrase), \OPENSSL_RAW_DATA, $iv);

		if (false === $encrypted) {
			return false;
		}

		$body = $iv . $encrypted;

		return \base64_encode($body . $this->mac($body, $pass_phrase));
	}

	#[Override]
	public function decrypt(string $message, #[SensitiveParameter] string $pass_phrase): false|string
	{
		$iv_len = \openssl_cipher_iv_length($this->cypher);

		if (false === $iv_len) {
			return false;
		}

		$data = \base64_decode($message, true);

		if (false === $data || \strlen($data) < $iv_len + self::MAC_LENGTH) {
			return false;
		}

		$body = \substr($data, 0, -self::MAC_LENGTH);

		// Checked before anything is decrypted, in constant time: a message altered, cut, made for
		// another cypher or under another pass phrase is refused whole, and never reaches the
		// cypher, whose padding errors would otherwise tell an attacker about the plaintext.
		if (!\hash_equals($this->mac($body, $pass_phrase), \substr($data, -self::MAC_LENGTH))) {
			return false;
		}

		$iv         = $iv_len > 0 ? \substr($body, 0, $iv_len) : '';
		$ciphertext = \substr($body, $iv_len);

		return \openssl_decrypt($ciphertext, $this->cypher, self::key('enc', $pass_phrase), \OPENSSL_RAW_DATA, $iv);
	}

	/**
	 * The tag of a message: HMAC-SHA256 of the cypher's name and the IV and ciphertext, under a key
	 * of its own.
	 */
	private function mac(string $body, #[SensitiveParameter] string $pass_phrase): string
	{
		return \hash_hmac('sha256', $this->cypher . "\0" . $body, self::key('mac', $pass_phrase), true);
	}

	/**
	 * A key for one use, derived from the pass phrase: encrypting and authenticating never share one.
	 */
	private static function key(string $use, #[SensitiveParameter] string $pass_phrase): string
	{
		return \hash_hmac('sha256', 'oz.crypt.' . $use, $pass_phrase, true);
	}
}
