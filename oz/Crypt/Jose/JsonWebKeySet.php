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

use Throwable;

/**
 * A JSON web key set (RFC 7517, section 5): the keys a party signs with, each found by its id.
 *
 * Read from what a party publishes, a key this class cannot check with (an encryption key, another
 * kind or curve, an RSA modulus under 2048 bits) is left out rather than refusing the set: a party
 * may publish keys for other uses beside its signing ones.
 */
final readonly class JsonWebKeySet
{
	/**
	 * @param list<array{kid: null|string, key: PublicKey}> $keys
	 */
	private function __construct(private array $keys) {}

	/**
	 * @param list<array{kid: null|string, key: PublicKey}> $keys
	 */
	public static function of(array $keys = []): self
	{
		return new self($keys);
	}

	/**
	 * Reads a set from its JSON form, `{"keys": [...]}`.
	 *
	 * @param array<array-key, mixed> $set
	 */
	public static function fromArray(array $set): self
	{
		$keys = [];

		foreach ((array) ($set['keys'] ?? []) as $jwk) {
			if (!\is_array($jwk)) {
				continue;
			}

			try {
				$key = PublicKey::fromJwk($jwk);
			} catch (Throwable) {
				continue;
			}

			$kid    = $jwk['kid'] ?? null;
			$keys[] = ['kid' => \is_string($kid) ? $kid : null, 'key' => $key];
		}

		return new self($keys);
	}

	/**
	 * The key a token's header names: the one of its `kid` and algorithm; without a `kid`, the only
	 * key of that algorithm, never one picked among several.
	 */
	public function find(?string $kid, string $algorithm): ?PublicKey
	{
		$found = [];

		foreach ($this->keys as $entry) {
			if ($entry['key']->algorithm !== $algorithm) {
				continue;
			}

			if (null !== $kid) {
				if ($entry['kid'] === $kid) {
					return $entry['key'];
				}

				continue;
			}

			$found[] = $entry['key'];
		}

		return 1 === \count($found) ? $found[0] : null;
	}

	public function isEmpty(): bool
	{
		return [] === $this->keys;
	}

	/**
	 * The set in its JSON form, to be published.
	 *
	 * @return array{keys: list<array<string, string>>}
	 */
	public function toArray(): array
	{
		return ['keys' => \array_map(
			static fn (array $entry): array => $entry['key']->toJwk($entry['kid']),
			$this->keys
		)];
	}
}
