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

/**
 * The identity providers a project offers to sign in with: a name, used in the routes
 * (`/auth/identity/{name}/start`) and kept with each linked identity, to an entry whose `provider`
 * names a class implementing `OZONE\Core\Auth\Identity\Interfaces\IdentityProviderInterface`. An
 * entry set to `false` or `null` is off. None by default.
 *
 * Every entry takes `label` (what a button says) and `scopes` (in place of the provider's own);
 * secrets are read from the environment. For example:
 *
 * ```php
 * 'google' => [
 *     'provider'      => GoogleIdentityProvider::class,
 *     'client_id'     => env('GOOGLE_CLIENT_ID'),
 *     'client_secret' => env('GOOGLE_CLIENT_SECRET'),
 * ],
 * 'github' => [
 *     'provider'      => GitHubIdentityProvider::class,
 *     'client_id'     => env('GITHUB_CLIENT_ID'),
 *     'client_secret' => env('GITHUB_CLIENT_SECRET'),
 * ],
 * 'apple' => [
 *     'provider'    => AppleIdentityProvider::class,
 *     'client_id'   => env('APPLE_SERVICES_ID'),
 *     'team_id'     => env('APPLE_TEAM_ID'),
 *     'key_id'      => env('APPLE_KEY_ID'),
 *     'private_key' => env('APPLE_PRIVATE_KEY'),
 * ],
 * 'acme' => [
 *     'provider'      => OidcIdentityProvider::class,
 *     'label'         => 'Acme',
 *     'issuer'        => 'https://id.acme.example',
 *     'client_id'     => env('ACME_CLIENT_ID'),
 *     'client_secret' => env('ACME_CLIENT_SECRET'),
 * ],
 * ```
 *
 * The provider's redirect address to register is the route `oz:identity.callback` of the API scope:
 * `https://{api host}/auth/identity/{name}/callback`.
 */
return [];
