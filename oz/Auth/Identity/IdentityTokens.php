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

use OZONE\Core\Exceptions\RuntimeException;
use SensitiveParameter;

/**
 * What a token endpoint answers (RFC 6749, section 5.1, and OpenID Connect Core 1.0, section 3.1.3.3):
 * read from a provider's answer, and the shape a token endpoint of OZone's own answers in.
 */
final readonly class IdentityTokens
{
	public function __construct(
		#[SensitiveParameter]
		public string $access_token,
		public string $token_type = 'Bearer',
		public ?int $expires_in = null,
		#[SensitiveParameter]
		public ?string $refresh_token = null,
		public ?string $id_token = null,
		public ?string $scope = null,
	) {}

	/**
	 * Reads a token endpoint's answer. An answer naming an `error` (RFC 6749, section 5.2), or
	 * holding no access token, is refused.
	 *
	 * @param array<array-key, mixed> $answer
	 */
	public static function fromArray(array $answer): self
	{
		if (isset($answer['error'])) {
			throw new RuntimeException('OZ_IDENTITY_PROVIDER_REFUSED', [
				'_error'       => \is_string($answer['error']) ? $answer['error'] : null,
				'_description' => \is_string($answer['error_description'] ?? null) ? $answer['error_description'] : null,
			]);
		}

		$access = $answer['access_token'] ?? null;

		if (!\is_string($access) || '' === $access) {
			throw new RuntimeException('OZ_IDENTITY_PROVIDER_REFUSED', ['_reason' => 'no access token']);
		}

		$expires = $answer['expires_in'] ?? null;

		return new self(
			$access,
			\is_string($answer['token_type'] ?? null) ? $answer['token_type'] : 'Bearer',
			\is_int($expires) || (\is_string($expires) && \ctype_digit($expires)) ? (int) $expires : null,
			\is_string($answer['refresh_token'] ?? null) ? $answer['refresh_token'] : null,
			\is_string($answer['id_token'] ?? null) ? $answer['id_token'] : null,
			\is_string($answer['scope'] ?? null) ? $answer['scope'] : null,
		);
	}

	/**
	 * The answer as a token endpoint writes it, members with no value left out.
	 *
	 * @return array<string, int|string>
	 */
	public function toArray(): array
	{
		return \array_filter([
			'access_token'  => $this->access_token,
			'token_type'    => $this->token_type,
			'expires_in'    => $this->expires_in,
			'refresh_token' => $this->refresh_token,
			'id_token'      => $this->id_token,
			'scope'         => $this->scope,
		], static fn ($value): bool => null !== $value);
	}
}
