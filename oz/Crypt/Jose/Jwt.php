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
use Throwable;

/**
 * A JSON web token signed with a JSON web signature in its compact form (RFC 7519, RFC 7515), read or
 * made.
 *
 * Only the algorithms of {@see PublicKey::ALGORITHMS} are read or made: a token naming `none`, an
 * HMAC or anything else is never checked with, so a key is never used for an algorithm it was not
 * made for. Reading a token checks nothing but its shape; {@see self::verify()} checks the
 * signature, {@see self::isCurrent()} its times, and what its claims must say is its reader's to
 * check.
 */
final readonly class Jwt
{
	/** The deepest a header or a claims set may nest. */
	private const int MAX_DEPTH = 16;

	/**
	 * @param array<string, mixed> $header
	 * @param array<string, mixed> $claims
	 */
	private function __construct(
		public array $header,
		public array $claims,
		private string $signing_input,
		private string $signature,
	) {}

	/**
	 * Makes a signed token of a set of claims. The header names the key's algorithm and its id when
	 * it has one, beside what `$header` adds.
	 *
	 * @param array<string, mixed> $claims
	 * @param array<string, mixed> $header
	 */
	public static function sign(array $claims, PrivateKey $key, array $header = []): string
	{
		$header = ['alg' => $key->algorithm, 'typ' => 'JWT'] + $header;

		if (null !== $key->id) {
			$header['kid'] = $key->id;
		}

		$input = Base64Url::encode(self::json($header)) . '.' . Base64Url::encode(self::json($claims));
		$der   = $key->sign($input);

		$signature = PublicKey::ES256 === $key->algorithm
			? (Der::signatureToRaw($der, PublicKey::P256_SIZE) ?? throw new RuntimeException('OZ_JWT_INVALID'))
			: $der;

		return $input . '.' . Base64Url::encode($signature);
	}

	/**
	 * Reads a token's three parts. Refused when it is not a compact JWS whose header and claims are
	 * JSON objects and whose header names an algorithm of {@see PublicKey::ALGORITHMS}.
	 */
	public static function parse(string $token): self
	{
		$parts = \explode('.', $token);

		if (3 !== \count($parts)) {
			throw self::invalid('not three parts');
		}

		[$head, $body, $sig] = $parts;

		$header    = self::object($head);
		$claims    = self::object($body);
		$signature = Base64Url::decode($sig);

		if (null === $signature || '' === $signature) {
			throw self::invalid('no signature');
		}

		if (!\in_array($header['alg'] ?? null, PublicKey::ALGORITHMS, true)) {
			throw self::invalid('algorithm not allowed');
		}

		// A critical extension is one the reader must understand: none is.
		if (isset($header['crit'])) {
			throw self::invalid('critical extension');
		}

		return new self($header, $claims, $head . '.' . $body, $signature);
	}

	/**
	 * The algorithm the header names, one of {@see PublicKey::ALGORITHMS}.
	 */
	public function algorithm(): string
	{
		return (string) $this->header['alg'];
	}

	public function keyId(): ?string
	{
		$kid = $this->header['kid'] ?? null;

		return \is_string($kid) ? $kid : null;
	}

	/**
	 * Whether the token was signed by a key's private half, the key of the algorithm the header
	 * names.
	 */
	public function verify(PublicKey $key): bool
	{
		if ($key->algorithm !== $this->algorithm()) {
			return false;
		}

		$signature = $this->signature;

		if (PublicKey::ES256 === $key->algorithm) {
			$signature = Der::signatureFromRaw($signature, PublicKey::P256_SIZE);

			if (null === $signature) {
				return false;
			}
		}

		return $key->verify($this->signing_input, $signature);
	}

	/**
	 * Whether the token was signed by the key of a set its header names.
	 */
	public function verifyWith(JsonWebKeySet $keys): bool
	{
		$key = $keys->find($this->keyId(), $this->algorithm());

		return null !== $key && $this->verify($key);
	}

	/**
	 * Whether the token is good at a time: it has an expiry (`exp`) still ahead, and is neither
	 * issued (`iat`) nor valid from (`nbf`) a time still to come, each with a leeway for clocks
	 * that disagree.
	 */
	public function isCurrent(int $now, int $leeway = 60): bool
	{
		$exp = $this->claims['exp'] ?? null;
		$iat = $this->claims['iat'] ?? null;
		$nbf = $this->claims['nbf'] ?? null;

		if (!\is_int($exp) || $exp + $leeway <= $now) {
			return false;
		}

		if (null !== $iat && (!\is_int($iat) || $iat - $leeway > $now)) {
			return false;
		}

		return null === $nbf || (\is_int($nbf) && $nbf - $leeway <= $now);
	}

	/**
	 * The audiences the token is for: its `aud`, a string or a list.
	 *
	 * @return list<string>
	 */
	public function audiences(): array
	{
		$aud = $this->claims['aud'] ?? null;

		if (\is_string($aud)) {
			return [$aud];
		}

		return \is_array($aud) ? \array_values(\array_filter($aud, \is_string(...))) : [];
	}

	/**
	 * A claim that is a string, or null when it is absent or not a string.
	 */
	public function string(string $claim): ?string
	{
		$value = $this->claims[$claim] ?? null;

		return \is_string($value) ? $value : null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function object(string $part): array
	{
		$json = Base64Url::decode($part);

		try {
			$value = null === $json ? null : \json_decode($json, true, self::MAX_DEPTH, \JSON_THROW_ON_ERROR);
		} catch (Throwable) {
			$value = null;
		}

		if (!\is_array($value) || \array_is_list($value) && [] !== $value) {
			throw self::invalid('not a JSON object');
		}

		/** @var array<string, mixed> $value */
		return $value;
	}

	/**
	 * @param array<string, mixed> $value
	 */
	private static function json(array $value): string
	{
		return \json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
	}

	private static function invalid(string $reason): RuntimeException
	{
		return new RuntimeException('OZ_JWT_INVALID', ['_reason' => $reason]);
	}
}
