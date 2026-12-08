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

namespace OZONE\Core\Router\Guards;

use Override;
use OZONE\Core\App\Context;
use OZONE\Core\Auth\AuthUsers;
use OZONE\Core\Exceptions\UnauthenticatedException;
use OZONE\Core\Exceptions\UnauthorizedException;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\RouteSharedOptions;

/**
 * Class AuthenticatedAuthUserRouteGuard.
 */
final class AuthenticatedAuthUserRouteGuard extends AbstractRouteGuard
{
	/**
	 * AuthenticatedAuthUserRouteGuard constructor.
	 *
	 * > Allowed user type may be empty.
	 */
	public function __construct(
		private readonly array $allowed_user_types,
	) {}

	#[Override]
	public function toRules(): array
	{
		return [
			'types'  => $this->allowed_user_types,
		];
	}

	#[Override]
	public static function fromRules(array $rules): static
	{
		$types  = $rules['types'] ?? [];

		return new self($types);
	}

	/**
	 * A page request with nobody signed in is redirected to the route's sign-in route, or the
	 * project's ({@see self::sendToSignIn()}); any other refusal is thrown.
	 *
	 * @throws UnauthenticatedException|UnauthorizedException
	 */
	#[Override]
	public function check(RouteInfo $ri): bool
	{
		$context  = $ri->getContext();

		try {
			authUsers($context)->assertUserIsAuthenticated();
		} catch (UnauthenticatedException $e) {
			self::sendToSignIn($ri);

			throw $e;
		}

		$u = user();

		if (!empty($this->allowed_user_types)) {
			if (!\in_array($u->getAuthUserType(), $this->allowed_user_types, true)) {
				throw new UnauthorizedException('OZ_ERROR_USER_TYPE_NOT_ALLOWED', [
					'_reason'     => 'User type not allowed',
					'_user'       => AuthUsers::selector($u),
					'_allowed'    => $this->allowed_user_types,
				]);
			}
		}

		return true;
	}

	/**
	 * Redirects a page request (one not answered in JSON, read with GET or HEAD) to the sign-in route
	 * this route names, or the project's (`OZ_AUTH_SIGN_IN_ROUTE`), with the address it asked for in
	 * {@see AuthUsers::SIGN_IN_NEXT_PARAM}: its path and query, relative to the scope's path and the
	 * base the route names ({@see RouteSharedOptions::signInBase()}), so the page that reads it reads
	 * a path of its own. Returns where there is none to send it to, or where the route refusing is
	 * that sign-in route itself, so the caller answers 401 as before.
	 */
	private static function sendToSignIn(RouteInfo $ri): void
	{
		$context = $ri->getContext();
		$request = $context->getRequest();

		if ($context->shouldReturnJSON() || !\in_array(\strtoupper($request->getMethod()), ['GET', 'HEAD'], true)) {
			return;
		}

		$route = $ri->route();
		$name  = AuthUsers::signInRoute($context, $route->getOptions()->getSignInRoute());

		if (null === $name || $name === $route->getName()) {
			return;
		}

		$uri   = $request->getUri();
		$query = $uri->getQuery();
		$path  = self::underBase($uri->getPath(), Context::scopePath() . $route->getOptions()->getSignInBase());

		$context->redirectRoute(
			$name,
			[],
			[AuthUsers::SIGN_IN_NEXT_PARAM => $path . ('' === $query ? '' : '?' . $query)],
			true,
			303
		);
	}

	/**
	 * A path of the host as a path under `$base`: `/admin/orders` under `/admin` is `/orders`, and
	 * the base itself is `/`. A path outside the base is kept whole.
	 */
	private static function underBase(string $path, string $base): string
	{
		if ('' === $base) {
			return $path;
		}

		if ($path === $base) {
			return '/';
		}

		return \str_starts_with($path, $base . '/') ? \substr($path, \strlen($base)) : $path;
	}
}
