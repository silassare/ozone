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
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;

/**
 * The sign-in page of a project, as `OZ_AUTH_SIGN_IN_ROUTE` names one, and pages a signed-out visitor
 * is sent from: one sent to it, one sent to a sign-in page of its own, and one that is its own sign-in
 * page.
 *
 * Only their names and their paths are of interest: the pages of an authorization link link to the
 * sign-in page, and the test reads the links and the redirects rather than following them.
 */
final class SignInPageRoutesProvider extends BaseService
{
	public static function registerRoutes(Router $router): void
	{
		$router->get('/sign-in', static function (RouteInfo $ri) {
			$s = new self($ri);
			$s->json()->setDone();

			return $s->respond();
		})->name('app:sign-in');

		$page = static function (RouteInfo $ri) {
			$s = new self($ri);
			$s->json()->setDone();

			return $s->respond();
		};

		$router->get('/account', $page)
			->name('app:account')
			->withAuthenticatedUser();
		$router->post('/account', $page)
			->name('app:account-write')
			->withAuthenticatedUser();
		$router->get('/staff/sign-in', $page)->name('app:staff-sign-in');
		$router->get('/staff', $page)
			->name('app:staff')
			->withAuthenticatedUser()
			->signInRoute('app:staff-sign-in');
		// A page of an app served at `/staff`, whose sign-in page reads `next` as its own path.
		$router->get('/staff/reports', $page)
			->name('app:staff-reports')
			->withAuthenticatedUser()
			->signInRoute('app:staff-sign-in')
			->signInBase('/staff');
		$router->get('/vault', $page)
			->name('app:vault')
			->withAuthenticatedUser()
			->signInRoute('app:vault');
	}

	public static function apiDoc(ApiDoc $doc): void {}
}
