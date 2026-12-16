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

namespace OZONE\Core\Auth\Identity\Interfaces;

use OZONE\Core\Auth\Identity\IdentityClaims;
use OZONE\Core\Auth\Identity\IdentityRequest;
use OZONE\Core\Auth\Identity\IdentityTokens;

/**
 * A site people sign in with: where a flow sends the browser, how the code it brings back becomes
 * tokens, and who the tokens say the person is.
 *
 * Declared in `oz.auth.identity.providers`, a name to an entry whose `provider` names the class and
 * whose other members configure it.
 */
interface IdentityProviderInterface
{
	/**
	 * Makes the provider from its entry in `oz.auth.identity.providers`.
	 *
	 * @param string               $name   the name the project gave it
	 * @param array<string, mixed> $config its entry
	 */
	public static function fromConfig(string $name, array $config): self;

	/**
	 * The name the project gave the provider.
	 */
	public function getName(): string;

	/**
	 * What a button offering it says.
	 */
	public function getLabel(): string;

	/**
	 * The address the browser is sent to, carrying the flow's state, nonce and PKCE challenge.
	 */
	public function authorizeUrl(IdentityRequest $request): string;

	/**
	 * Trades the code the browser brought back for tokens, with the flow's PKCE verifier.
	 */
	public function exchange(string $code, IdentityRequest $request): IdentityTokens;

	/**
	 * Who the tokens say the person is, everything they carry checked first.
	 *
	 * @param array<string, string> $callback what the provider sent the callback beside its code and
	 *                                        state (Apple sends the person's name there, and only there)
	 */
	public function identityOf(IdentityTokens $tokens, IdentityRequest $request, array $callback = []): IdentityClaims;
}
