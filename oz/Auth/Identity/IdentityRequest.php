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

namespace OZONE\Core\Auth\Identity;

use OZONE\Core\Auth\Identity\Enums\IdentityIntent;
use OZONE\Core\Crypt\Base64Url;

/**
 * One flow with an identity provider, from the address it is sent to until it comes back: what it
 * was started for and where it ends, and the secrets that bind its answer to it (OAuth 2.0's
 * `state`, OpenID Connect's `nonce`, and the PKCE verifier of RFC 7636).
 *
 * Kept in the session of the browser that started it, and taken once: an answer is accepted only in
 * that browser, for that flow, before it expires.
 */
final readonly class IdentityRequest
{
	public function __construct(
		public string $provider,
		public string $state,
		public string $nonce,
		public string $code_verifier,
		public string $redirect_uri,
		public IdentityIntent $intent,
		public string $user_type,
		public string $next,
		public int $expire_at,
	) {}

	/**
	 * A new flow, its secrets drawn now.
	 */
	public static function start(
		string $provider,
		string $redirect_uri,
		IdentityIntent $intent,
		string $user_type,
		string $next,
		int $lifetime,
	): self {
		return new self(
			$provider,
			self::secret(),
			self::secret(),
			self::secret(),
			$redirect_uri,
			$intent,
			$user_type,
			$next,
			\time() + $lifetime,
		);
	}

	/**
	 * The PKCE challenge of the verifier, by the S256 method.
	 */
	public function codeChallenge(): string
	{
		return Base64Url::encode(\hash('sha256', $this->code_verifier, true));
	}

	public function isExpired(): bool
	{
		return $this->expire_at < \time();
	}

	/**
	 * @return array<string, int|string>
	 */
	public function toArray(): array
	{
		return [
			'provider'      => $this->provider,
			'state'         => $this->state,
			'nonce'         => $this->nonce,
			'code_verifier' => $this->code_verifier,
			'redirect_uri'  => $this->redirect_uri,
			'intent'        => $this->intent->value,
			'user_type'     => $this->user_type,
			'next'          => $this->next,
			'expire_at'     => $this->expire_at,
		];
	}

	/**
	 * Revives a flow from what {@see self::toArray()} kept, or null when that is not one.
	 */
	public static function fromArray(mixed $kept): ?self
	{
		if (!\is_array($kept)) {
			return null;
		}

		foreach (['provider', 'state', 'nonce', 'code_verifier', 'redirect_uri', 'intent', 'user_type', 'next'] as $key) {
			if (!\is_string($kept[$key] ?? null)) {
				return null;
			}
		}

		$intent = IdentityIntent::tryFrom($kept['intent']);

		if (null === $intent || !\is_int($kept['expire_at'] ?? null)) {
			return null;
		}

		return new self(
			$kept['provider'],
			$kept['state'],
			$kept['nonce'],
			$kept['code_verifier'],
			$kept['redirect_uri'],
			$intent,
			$kept['user_type'],
			$kept['next'],
			$kept['expire_at'],
		);
	}

	/**
	 * 256 bits, base64url: a state, a nonce, a PKCE verifier (43 characters, RFC 7636's least).
	 */
	private static function secret(): string
	{
		return Base64Url::encode(\random_bytes(32));
	}
}
