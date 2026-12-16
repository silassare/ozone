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

/**
 * Who a provider says a person is: OpenID Connect's standard claims (OpenID Connect Core 1.0,
 * section 5.1) that an account is found, linked or made with, under their names there.
 *
 * Read from what a provider answers ({@see self::fromClaims()}), and written back under the same
 * names ({@see self::toClaims()}), which is what a provider of identities answers in its own turn.
 */
final readonly class IdentityClaims
{
	/** The longest subject kept, as `oz_user_identities` keeps it. */
	public const int SUBJECT_MAX_LENGTH = 255;

	/**
	 * @param string      $provider the provider, as the project names it in `oz.auth.identity.providers`
	 * @param string      $subject  who the person is at the provider (`sub`), never reassigned there
	 * @param null|string $issuer   the issuer that vouched for it (`iss`), when it says one
	 */
	public function __construct(
		public string $provider,
		public string $subject,
		public ?string $email = null,
		public bool $email_verified = false,
		public ?string $name = null,
		public ?string $given_name = null,
		public ?string $family_name = null,
		public ?string $picture = null,
		public ?string $locale = null,
		public ?string $issuer = null,
	) {
		if ('' === $subject || \strlen($subject) > self::SUBJECT_MAX_LENGTH) {
			throw new RuntimeException('OZ_IDENTITY_REFUSED', ['_reason' => 'subject empty or too long']);
		}
	}

	/**
	 * Reads the claims a provider answered. `sub` is required; a claim of the wrong type is left out.
	 * `email_verified` is true only when the provider says so, as a boolean or as the string `true`,
	 * as some providers write it.
	 *
	 * @param array<array-key, mixed> $claims
	 */
	public static function fromClaims(string $provider, array $claims): self
	{
		$sub = $claims['sub'] ?? null;

		if (\is_int($sub)) {
			$sub = (string) $sub;
		}

		if (!\is_string($sub)) {
			throw new RuntimeException('OZ_IDENTITY_REFUSED', ['_reason' => 'no subject']);
		}

		$verified = $claims['email_verified'] ?? false;

		return new self(
			$provider,
			$sub,
			self::text($claims, 'email'),
			true === $verified || 'true' === $verified,
			self::text($claims, 'name'),
			self::text($claims, 'given_name'),
			self::text($claims, 'family_name'),
			self::text($claims, 'picture'),
			self::text($claims, 'locale'),
			self::text($claims, 'iss'),
		);
	}

	/**
	 * The claims under OpenID Connect's names, those with no value left out.
	 *
	 * @return array<string, bool|string>
	 */
	public function toClaims(): array
	{
		$claims = [
			'iss'            => $this->issuer,
			'sub'            => $this->subject,
			'email'          => $this->email,
			'email_verified' => null === $this->email ? null : $this->email_verified,
			'name'           => $this->name,
			'given_name'     => $this->given_name,
			'family_name'    => $this->family_name,
			'picture'        => $this->picture,
			'locale'         => $this->locale,
		];

		return \array_filter($claims, static fn ($value): bool => null !== $value);
	}

	/**
	 * The email address, when the provider says it verified it.
	 */
	public function verifiedEmail(): ?string
	{
		return $this->email_verified ? $this->email : null;
	}

	/**
	 * The same claims, with those another answer of the same subject has and these lack.
	 */
	public function completedWith(self $other): self
	{
		if ($other->subject !== $this->subject) {
			return $this;
		}

		$email    = $this->email ?? $other->email;
		$verified = null !== $this->email ? $this->email_verified : $other->email_verified;

		return new self(
			$this->provider,
			$this->subject,
			$email,
			$verified,
			$this->name ?? $other->name,
			$this->given_name ?? $other->given_name,
			$this->family_name ?? $other->family_name,
			$this->picture ?? $other->picture,
			$this->locale ?? $other->locale,
			$this->issuer ?? $other->issuer,
		);
	}

	/**
	 * @param array<array-key, mixed> $claims
	 */
	private static function text(array $claims, string $name): ?string
	{
		$value = $claims[$name] ?? null;

		return \is_string($value) && '' !== $value ? $value : null;
	}
}
