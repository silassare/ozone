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
use OZONE\Core\Auth\ActingAs;
use OZONE\Core\Auth\AuthUsers;
use OZONE\Core\Auth\Events\ActingAsGranted;
use OZONE\Core\Auth\Interfaces\ActingAsAuthenticationMethodInterface;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;

/**
 * A grant route, as a project or a plugin writes one around `ActingAs::grant()`, and a route
 * saying who a request is.
 */
final class ActingAsRoutesProvider extends BaseService
{
	public static function registerRoutes(Router $router): void
	{
		$router->post('/test-acting-as/grant', static function (RouteInfo $ri) {
			$request = $ri->getContext()->getRequest();
			$user    = AuthUsers::identifyBySelector([
				AuthUsers::FIELD_AUTH_USER_TYPE             => 'user',
				AuthUsers::FIELD_AUTH_USER_IDENTIFIER_TYPE  => 'email',
				AuthUsers::FIELD_AUTH_USER_IDENTIFIER_VALUE => (string) $request->getUnsafeFormField('email'),
			]);
			$events = [];

			$off = ActingAsGranted::listen(static function (ActingAsGranted $e) use (&$events): void {
				$events[] = [
					'granted_by' => $e->granted_by,
					'acting_as'  => $e->acting_as,
					'origin'     => $e->origin,
					'expire_at'  => $e->expire_at,
					'ref'        => $e->ref,
				];
			});

			$lifetime = $request->getUnsafeFormField('lifetime');
			$granted  = ActingAs::grant(
				$ri->getContext(),
				$user ?? throw new \RuntimeException('No such user.'),
				(string) $request->getUnsafeFormField('origin'),
				null === $lifetime ? null : (int) $lifetime
			);

			$off();

			return self::answer($ri, ['granted' => $granted, 'events' => $events]);
		})->name('test:acting-as:grant');

		$router->get('/test-acting-as/whoami', static function (RouteInfo $ri) {
			$context = $ri->getContext();
			$auth    = $context->auth();

			return self::answer($ri, [
				'user'       => $auth->user()->getAuthIdentifier(),
				'acting_for' => $auth instanceof ActingAsAuthenticationMethodInterface ? $auth->actingFor()->getAuthIdentifier() : null,
				'acting_as'  => $context->authState()->isActingAs(),
				'scoped'     => $auth->isScoped(),
			]);
		})->name('test:acting-as:whoami');
	}

	private static function answer(RouteInfo $ri, array $data): mixed
	{
		$s = new self($ri);
		$s->json()
			->setDone()
			->setData($data);

		return $s->respond();
	}
}
