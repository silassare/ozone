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

namespace OZONE\Core\Auth\Identity\Providers;

use Override;
use OZONE\Core\Auth\Identity\IdentityClaims;
use OZONE\Core\Crypt\Jose\Jwt;
use OZONE\Core\Crypt\Jose\PrivateKey;
use Throwable;

/**
 * Sign in with Apple, as an OpenID Connect provider.
 *
 * Its client secret is no fixed text but a token signed with the project's private key from Apple
 * (ES256), made for each exchange and good five minutes. Its entry in `oz.auth.identity.providers`
 * needs `client_id` (the Services ID), `team_id`, `key_id` and `private_key` (the `.p8` key's PEM,
 * from the environment). Asking for the name or the email address makes Apple post its answer to
 * the callback (`response_mode=form_post`); the name is in that answer, on the first authorization
 * only, and never in the ID token.
 */
class AppleIdentityProvider extends OidcIdentityProvider
{
	public const string ISSUER = 'https://appleid.apple.com';

	/** How long a client secret is good, in seconds. */
	public const int CLIENT_SECRET_LIFETIME = 300;

	#[Override]
	public function issuer(): string
	{
		return self::ISSUER;
	}

	#[Override]
	protected function clientSecret(): string
	{
		$now = \time();

		return Jwt::sign([
			'iss' => $this->required('team_id'),
			'iat' => $now,
			'exp' => $now + self::CLIENT_SECRET_LIFETIME,
			'aud' => self::ISSUER,
			'sub' => $this->clientId(),
		], PrivateKey::fromPem($this->required('private_key'), $this->required('key_id')));
	}

	#[Override]
	protected function authorizeParams(): array
	{
		return ['response_mode' => 'form_post'] + parent::authorizeParams();
	}

	#[Override]
	protected function scopes(array $default): array
	{
		return parent::scopes(['openid', 'email', 'name']);
	}

	#[Override]
	protected function fromCallback(IdentityClaims $claims, array $callback): IdentityClaims
	{
		try {
			$user = \json_decode($callback['user'] ?? '', true, 4, \JSON_THROW_ON_ERROR);
		} catch (Throwable) {
			return $claims;
		}

		$name   = \is_array($user) && \is_array($user['name'] ?? null) ? $user['name'] : [];
		$given  = \is_string($name['firstName'] ?? null) && '' !== $name['firstName'] ? $name['firstName'] : null;
		$family = \is_string($name['lastName'] ?? null) && '' !== $name['lastName'] ? $name['lastName'] : null;

		if (null === $given && null === $family) {
			return $claims;
		}

		return $claims->completedWith(new IdentityClaims(
			$claims->provider,
			$claims->subject,
			name: \trim(($given ?? '') . ' ' . ($family ?? '')),
			given_name: $given,
			family_name: $family,
		));
	}
}
