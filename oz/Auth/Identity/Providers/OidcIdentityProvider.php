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
use OZONE\Core\Crypt\Jose\JsonWebKeySet;
use OZONE\Core\Crypt\Jose\Jwt;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Stores\CacheRegistry;
use Throwable;

/**
 * An OpenID Connect provider, found by its issuer's discovery document (OpenID Connect Discovery 1.0):
 * the authorization code flow with PKCE (S256), the ID token's signature checked with the issuer's
 * published keys, and its issuer, audience, times and nonce checked against the flow.
 *
 * Its entry in `oz.auth.identity.providers` names `issuer`, `client_id`, and `client_secret` for a
 * confidential client (sent in the token request's body, `client_secret_post`); `scopes` replaces
 * `openid email profile`, and `authorize_params` adds members to the authorization request.
 *
 * The discovery document is kept a day and the keys an hour; a token signed with a key the kept set
 * does not hold has the set fetched again, at most once a minute, so a provider's new key is taken
 * when it is first used.
 */
class OidcIdentityProvider extends AbstractIdentityProvider
{
	/** How long a discovery document is kept, in seconds. */
	public const int DISCOVERY_TTL = 86400;

	/** How long a key set is kept, in seconds. */
	public const int KEYS_TTL = 3600;

	/** The least time between two fetches of a key set, in seconds. */
	public const int KEYS_REFETCH_INTERVAL = 60;

	/** The clock difference allowed when the ID token's times are checked, in seconds. */
	public const int LEEWAY = 60;

	private const string CACHE = 'oz.auth.identity';

	#[Override]
	public function authorizeUrl(IdentityRequest $request): string
	{
		$params = [
			'response_type'         => 'code',
			'client_id'             => $this->clientId(),
			'redirect_uri'          => $request->redirect_uri,
			'scope'                 => \implode(' ', $this->scopes(['openid', 'email', 'profile'])),
			'state'                 => $request->state,
			'nonce'                 => $request->nonce,
			'code_challenge'        => $request->codeChallenge(),
			'code_challenge_method' => 'S256',
		] + $this->authorizeParams();

		return self::withQuery($this->endpoint('authorization_endpoint'), $params);
	}

	#[Override]
	public function exchange(string $code, IdentityRequest $request): IdentityTokens
	{
		$fields = [
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'redirect_uri'  => $request->redirect_uri,
			'client_id'     => $this->clientId(),
			'code_verifier' => $request->code_verifier,
		];

		$secret = $this->clientSecret();

		if (null !== $secret) {
			$fields['client_secret'] = $secret;
		}

		return IdentityTokens::fromArray($this->http()->postForm($this->endpoint('token_endpoint'), $fields));
	}

	#[Override]
	public function identityOf(IdentityTokens $tokens, IdentityRequest $request, array $callback = []): IdentityClaims
	{
		if (null === $tokens->id_token) {
			throw self::refused('no ID token');
		}

		try {
			$jwt = Jwt::parse($tokens->id_token);
		} catch (Throwable $t) {
			throw self::refused('ID token unreadable', $t);
		}

		if (!$jwt->verifyWith($this->keys(false)) && !$jwt->verifyWith($this->keys(true))) {
			throw self::refused('ID token signature');
		}

		$client    = $this->clientId();
		$audiences = $jwt->audiences();
		$nonce     = $jwt->string('nonce');

		if (!\in_array($jwt->string('iss'), $this->issuers(), true)) {
			throw self::refused('ID token issuer');
		}

		// A token for several audiences names the one it was given to (OpenID Connect Core 1.0,
		// section 3.1.3.7).
		if (!\in_array($client, $audiences, true) || (\count($audiences) > 1 && $jwt->string('azp') !== $client)) {
			throw self::refused('ID token audience');
		}

		if (!$jwt->isCurrent(\time(), self::LEEWAY)) {
			throw self::refused('ID token expired');
		}

		if (null === $nonce || !\hash_equals($request->nonce, $nonce)) {
			throw self::refused('ID token nonce');
		}

		$claims = IdentityClaims::fromClaims($this->name, $jwt->claims);

		// What the ID token leaves out, the user information endpoint may say, of the same subject.
		$userinfo = $this->discovery()['userinfo_endpoint'] ?? null;

		if ((null === $claims->email || null === $claims->name) && \is_string($userinfo)) {
			$more = $this->http()->getJson($userinfo, ['Authorization' => 'Bearer ' . $tokens->access_token]);

			$claims = $claims->completedWith(IdentityClaims::fromClaims($this->name, $more));
		}

		return $this->fromCallback($claims, $callback);
	}

	/**
	 * The issuer, from the entry's `issuer`.
	 */
	public function issuer(): string
	{
		return \rtrim($this->required('issuer'), '/');
	}

	/**
	 * The values an ID token's `iss` may have: the issuer, as discovery names it.
	 *
	 * @return list<string>
	 */
	protected function issuers(): array
	{
		return [$this->issuer()];
	}

	/**
	 * Members added to the authorization request: the entry's `authorize_params`.
	 *
	 * @return array<string, string>
	 */
	protected function authorizeParams(): array
	{
		$params = $this->config['authorize_params'] ?? [];
		$kept   = [];

		foreach (\is_array($params) ? $params : [] as $key => $value) {
			if (\is_string($key) && \is_scalar($value)) {
				$kept[$key] = (string) $value;
			}
		}

		return $kept;
	}

	/**
	 * The claims, with what the provider sent the callback itself: nothing, unless a provider says
	 * more there.
	 *
	 * @param array<string, string> $callback
	 */
	protected function fromCallback(IdentityClaims $claims, array $callback): IdentityClaims
	{
		return $claims;
	}

	/**
	 * The issuer's discovery document, kept a day. Its `issuer` must be the one configured, exactly
	 * (OpenID Connect Discovery 1.0, section 4.3).
	 *
	 * @return array<array-key, mixed>
	 */
	protected function discovery(): array
	{
		$issuer = $this->issuer();
		$store  = CacheRegistry::persistent(self::CACHE);
		$key    = 'discovery.' . \hash('sha256', $issuer);
		$doc    = $store->get($key);

		if (!\is_array($doc)) {
			$doc = $this->http()->getJson($issuer . '/.well-known/openid-configuration');

			if (($doc['issuer'] ?? null) !== $issuer && \rtrim((string) ($doc['issuer'] ?? ''), '/') !== $issuer) {
				throw self::refused('discovery names another issuer');
			}

			$store->set($key, $doc, self::DISCOVERY_TTL);
		}

		return $doc;
	}

	/**
	 * An endpoint the discovery document names.
	 */
	protected function endpoint(string $name): string
	{
		$url = $this->discovery()[$name] ?? null;

		if (!\is_string($url) || '' === $url) {
			throw new RuntimeException('OZ_IDENTITY_PROVIDER_REFUSED', ['_reason' => 'discovery has no ' . $name]);
		}

		return $url;
	}

	/**
	 * The issuer's keys, kept an hour; fetched again when `$again` asks it and the kept set is a
	 * minute old at least.
	 */
	protected function keys(bool $again): JsonWebKeySet
	{
		$uri   = $this->endpoint('jwks_uri');
		$store = CacheRegistry::persistent(self::CACHE);
		$key   = 'keys.' . \hash('sha256', $uri);
		$kept  = $store->get($key);
		$at    = \is_array($kept) && \is_int($kept['at'] ?? null) ? $kept['at'] : null;

		if (null === $at || ($again && $at + self::KEYS_REFETCH_INTERVAL <= \time())) {
			$kept = ['at' => \time(), 'set' => $this->http()->getJson($uri)];

			$store->set($key, $kept, self::KEYS_TTL);
		} elseif ($again) {
			// Fetched less than a minute ago: the set has not changed for this token.
			return JsonWebKeySet::of();
		}

		return JsonWebKeySet::fromArray(\is_array($kept['set'] ?? null) ? $kept['set'] : []);
	}

	protected static function refused(string $reason, ?Throwable $previous = null): RuntimeException
	{
		return new RuntimeException('OZ_IDENTITY_REFUSED', ['_reason' => $reason], $previous);
	}

	/**
	 * @param array<string, string> $params
	 */
	protected static function withQuery(string $url, array $params): string
	{
		return $url . (\str_contains($url, '?') ? '&' : '?') . \http_build_query($params, '', '&', \PHP_QUERY_RFC3986);
	}
}
