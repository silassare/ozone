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

namespace OZONE\Tests\Auth\Identity;

use Override;
use OZONE\Core\Auth\Identity\Providers\OidcIdentityProvider;
use OZONE\Core\Crypt\Jose\JsonWebKeySet;

/**
 * An OpenID Connect provider whose discovery document and keys are given (`test_keys`), not
 * fetched.
 *
 * @internal
 */
final class TestOidcProvider extends OidcIdentityProvider
{
	#[Override]
	protected function discovery(): array
	{
		return [
			'issuer'                 => $this->issuer(),
			'authorization_endpoint' => $this->issuer() . '/authorize',
			'token_endpoint'         => $this->issuer() . '/token',
			'jwks_uri'               => $this->issuer() . '/jwks',
		];
	}

	#[Override]
	protected function keys(bool $again): JsonWebKeySet
	{
		$keys = $this->config['test_keys'] ?? null;

		return $keys instanceof JsonWebKeySet ? $keys : JsonWebKeySet::of();
	}
}
