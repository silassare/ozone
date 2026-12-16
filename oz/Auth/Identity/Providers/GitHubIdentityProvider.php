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
use OZONE\Core\Auth\Identity\IdentityRequest;
use OZONE\Core\Auth\Identity\IdentityTokens;
use OZONE\Core\Exceptions\RuntimeException;

/**
 * GitHub, an OAuth 2.0 provider with no OpenID Connect: the person is who its REST API says the
 * token belongs to (`GET /user`), their numeric id the subject, and their email address the primary
 * one GitHub verified (`GET /user/emails`), never the public profile's.
 *
 * Its entry in `oz.auth.identity.providers` needs `client_id` and `client_secret` (an OAuth app's,
 * or a GitHub App's). `authorize_url`, `token_url` and `api_url` replace GitHub's own addresses,
 * for GitHub Enterprise Server or a stand-in.
 *
 * The flow carries a state and a PKCE challenge as every flow does. No ID token is issued, so no
 * nonce is checked: the state, kept in the browser's session, binds the code to the flow.
 */
class GitHubIdentityProvider extends AbstractIdentityProvider
{
	public const string AUTHORIZE_URL = 'https://github.com/login/oauth/authorize';
	public const string TOKEN_URL     = 'https://github.com/login/oauth/access_token';
	public const string API_URL       = 'https://api.github.com';

	#[Override]
	public function authorizeUrl(IdentityRequest $request): string
	{
		$params = [
			'client_id'             => $this->clientId(),
			'redirect_uri'          => $request->redirect_uri,
			'scope'                 => \implode(' ', $this->scopes(['read:user', 'user:email'])),
			'state'                 => $request->state,
			'code_challenge'        => $request->codeChallenge(),
			'code_challenge_method' => 'S256',
			'allow_signup'          => 'true',
		];

		$url = $this->optional('authorize_url') ?? self::AUTHORIZE_URL;

		return $url . '?' . \http_build_query($params, '', '&', \PHP_QUERY_RFC3986);
	}

	#[Override]
	public function exchange(string $code, IdentityRequest $request): IdentityTokens
	{
		return IdentityTokens::fromArray($this->http()->postForm($this->optional('token_url') ?? self::TOKEN_URL, [
			'client_id'     => $this->clientId(),
			'client_secret' => $this->required('client_secret'),
			'code'          => $code,
			'redirect_uri'  => $request->redirect_uri,
			'code_verifier' => $request->code_verifier,
		]));
	}

	#[Override]
	public function identityOf(IdentityTokens $tokens, IdentityRequest $request, array $callback = []): IdentityClaims
	{
		$api     = \rtrim($this->optional('api_url') ?? self::API_URL, '/');
		$headers = [
			'Authorization'        => 'Bearer ' . $tokens->access_token,
			'Accept'               => 'application/vnd.github+json',
			'X-GitHub-Api-Version' => '2022-11-28',
		];

		$user = $this->http()->getJson($api . '/user', $headers);
		$id   = $user['id'] ?? null;

		if (!\is_int($id)) {
			throw new RuntimeException('OZ_IDENTITY_REFUSED', ['_reason' => 'no user id']);
		}

		$email = null;

		foreach ($this->http()->getJson($api . '/user/emails', $headers) as $entry) {
			if (
				\is_array($entry)
				&& true === ($entry['primary'] ?? null)
				&& true === ($entry['verified'] ?? null)
				&& \is_string($entry['email'] ?? null)
			) {
				$email = $entry['email'];

				break;
			}
		}

		$name  = \is_string($user['name'] ?? null) && '' !== $user['name'] ? $user['name'] : null;
		$login = \is_string($user['login'] ?? null) && '' !== $user['login'] ? $user['login'] : null;
		$pic   = \is_string($user['avatar_url'] ?? null) && '' !== $user['avatar_url'] ? $user['avatar_url'] : null;

		return new IdentityClaims(
			$this->name,
			(string) $id,
			email: $email,
			email_verified: null !== $email,
			name: $name ?? $login,
			picture: $pic,
		);
	}
}
