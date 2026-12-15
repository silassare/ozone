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

namespace OZONE\Core\Auth\Methods;

use Override;
use OZONE\Core\Access\AccessRights;
use OZONE\Core\Access\Interfaces\AccessRightsInterface;
use OZONE\Core\App\Settings;
use OZONE\Core\Auth\Auth;
use OZONE\Core\Auth\AuthUsers;
use OZONE\Core\Auth\Enums\AuthorizationState;
use OZONE\Core\Auth\Interfaces\ActingAsAuthenticationMethodInterface;
use OZONE\Core\Auth\Interfaces\AuthUserInterface;
use OZONE\Core\Auth\Providers\ActingAsAuthorizationProvider;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Http\CorsPolicy;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Sessions\Session;
use OZONE\Core\Utils\Hasher;

/**
 * Class ActingAsAuth.
 *
 * A request authenticated as a user by a token another user granted ({@see \OZONE\Core\Auth\ActingAs}),
 * sent in the header `OZ_AUTH_ACTING_AS_HEADER_NAME` names. It is accepted while:
 *
 * - the authorization is granted and not expired (minutes long);
 * - the session it was granted from is open and still signed in as the user who granted it: signing
 *   out ends it;
 * - the request comes from the origin it was granted for, read from `Origin`, else from `Referer`;
 *   a request saying neither is refused.
 *
 * Unscoped: the user's own roles and rights apply. In no method list by default: a project that
 * previews as a user adds it to `OZ_AUTH_API_AUTH_METHODS` or `OZ_AUTH_WEB_AUTH_METHODS`.
 */
final class ActingAsAuth implements ActingAsAuthenticationMethodInterface
{
	private string $token = '';
	private ?AuthUserInterface $user = null;
	private ?AuthUserInterface $granted_by = null;

	private function __construct(private readonly RouteInfo $ri) {}

	#[Override]
	public static function get(RouteInfo $ri, string $realm): static
	{
		return new self($ri);
	}

	#[Override]
	public function satisfied(): bool
	{
		$this->token = \trim($this->ri->getContext()->getRequest()->getHeaderLine(self::headerName()));

		return '' !== $this->token;
	}

	/**
	 * @throws ForbiddenException
	 */
	#[Override]
	public function authenticate(): void
	{
		$auth = Auth::getByTokenHash(Hasher::hash64($this->token));

		if (!$auth) {
			throw new ForbiddenException(null, ['_reason' => 'Invalid acting-as token.']);
		}

		$provider = Auth::provider($this->ri->getContext(), $auth);

		if (!$provider instanceof ActingAsAuthorizationProvider) {
			throw new ForbiddenException('OZ_AUTH_INVALID_PROVIDER', [
				'_reason' => 'Not an acting-as authorization.',
			])->suspectObject($auth);
		}

		// Throws once it has expired.
		if (AuthorizationState::AUTHORIZED !== $provider->getState()) {
			throw new ForbiddenException('OZ_AUTH_NOT_AUTHORIZED')->suspectObject($auth);
		}

		$payload    = $auth->getPayload();
		$granted_by = AuthUsers::identifyBySelector([
			AuthUsers::FIELD_AUTH_USER_TYPE => (string) $payload->get(ActingAsAuthorizationProvider::PAYLOAD_GRANTED_BY_TYPE),
			AuthUsers::FIELD_AUTH_USER_ID   => (string) $payload->get(ActingAsAuthorizationProvider::PAYLOAD_GRANTED_BY_ID),
		]);
		$session = Session::findSessionByID((string) $payload->get(ActingAsAuthorizationProvider::PAYLOAD_SESSION));

		if (
			null === $granted_by
			|| null === $session
			|| $session->getOwnerType() !== $granted_by->getAuthUserType()
			|| $session->getOwnerID() !== $granted_by->getAuthIdentifier()
		) {
			throw new ForbiddenException('OZ_AUTH_NOT_AUTHORIZED', [
				'_reason' => 'The session that granted it is closed or signed out.',
			]);
		}

		$request = $this->ri->getContext()->getRequest();
		$origin  = CorsPolicy::normalize($request->getHeaderLine('Origin'))
			?? CorsPolicy::normalize($request->getHeaderLine('Referer'));

		if (null === $origin || $origin !== $payload->get(ActingAsAuthorizationProvider::PAYLOAD_ORIGIN)) {
			throw new ForbiddenException('OZ_AUTH_NOT_AUTHORIZED', [
				'_reason' => 'Not sent from the origin it was granted for.',
				'_origin' => $origin,
			]);
		}

		$user = $provider->getUser();

		if (!$user->isAuthUserValid()) {
			throw new ForbiddenException('OZ_AUTH_USER_UNVERIFIED')->suspectObject($user);
		}

		$this->user       = $user;
		$this->granted_by = $granted_by;
	}

	/**
	 * @throws ForbiddenException
	 */
	#[Override]
	public function user(): AuthUserInterface
	{
		if (null === $this->user) {
			$this->authenticate();
		}

		/** @var AuthUserInterface */
		return $this->user;
	}

	/**
	 * @throws ForbiddenException
	 */
	#[Override]
	public function actingFor(): AuthUserInterface
	{
		if (null === $this->granted_by) {
			$this->authenticate();
		}

		/** @var AuthUserInterface */
		return $this->granted_by;
	}

	/**
	 * @throws ForbiddenException
	 */
	#[Override]
	public function getAccessRights(): AccessRightsInterface
	{
		return AccessRights::of($this->user());
	}

	#[Override]
	public function isScoped(): bool
	{
		return false;
	}

	/**
	 * @throws ForbiddenException
	 */
	#[Override]
	public function ask(): void
	{
		throw new ForbiddenException('OZ_AUTH_NOT_AUTHORIZED');
	}

	/**
	 * The header the token is sent in.
	 */
	public static function headerName(): string
	{
		return (string) Settings::get('oz.auth', 'OZ_AUTH_ACTING_AS_HEADER_NAME');
	}
}
