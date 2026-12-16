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

/**
 * Google, as an OpenID Connect provider: its issuer is fixed, and its ID tokens name it with or
 * without the scheme, as Google documents.
 *
 * Its entry in `oz.auth.identity.providers` needs `client_id` and `client_secret`.
 */
class GoogleIdentityProvider extends OidcIdentityProvider
{
	public const string ISSUER = 'https://accounts.google.com';

	#[Override]
	public function issuer(): string
	{
		return self::ISSUER;
	}

	#[Override]
	protected function issuers(): array
	{
		return [self::ISSUER, 'accounts.google.com'];
	}
}
