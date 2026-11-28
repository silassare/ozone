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

namespace __PLH_NAMESPACE__;

use OZONE\Core\App\Service as BaseService;
use OZONE\Core\REST\ApiDoc;
use OZONE\Core\Router\Guards\PasswordProtectedRouteGuard;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;

/**
 * A page behind a password, as a project protects one with `PasswordProtectedRouteGuard`.
 */
final class GrantedPageRoutesProvider extends BaseService
{
	public static function registerRoutes(Router $router): void
	{
		// GET and POST: the access grant form posts back to the page it protects.
		$router->map(['GET', 'POST'], '/members', static function (RouteInfo $ri) {
			$s = new self($ri);
			$s->json()->setDone('members only');

			return $s->respond();
		})->name('app:members')
			->guard(static fn () => new PasswordProtectedRouteGuard('open sesame'));
	}

	public static function apiDoc(ApiDoc $doc): void {}
}
