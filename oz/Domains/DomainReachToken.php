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

namespace OZONE\Core\Domains;

use Override;
use OZONE\Core\App\Context;
use OZONE\Core\Exceptions\NotFoundException;
use OZONE\Core\Http\Body;
use OZONE\Core\Http\Response;
use OZONE\Core\Router\Interfaces\RouteProviderInterface;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;

/**
 * Class DomainReachToken.
 *
 * The `oz:domain-token` route, `GET /.well-known/oz-domain` in every scope: the token the project
 * serves for the host asked ({@see CustomDomains::token()}), when that host is a domain attached to
 * the scope answering, and 404 otherwise. A domain whose answer carries it leads to this scope of
 * this project, whatever stands between them.
 */
final class DomainReachToken implements RouteProviderInterface
{
	public const string ROUTE = 'oz:domain-token';

	/**
	 * The answer to a request for the token.
	 *
	 * @throws NotFoundException when the host asked is no domain attached to this scope
	 */
	public static function answer(Context $context): Response
	{
		$host = \strtolower($context->getRequest()->getUri()->getHost());

		// A host the router serves as another is an attached domain of this scope, and only then.
		if ('' === $host || CustomDomains::routingHost($context) === $host) {
			throw new NotFoundException();
		}

		return $context->getResponse()
			->withHeader('Content-Type', 'text/plain; charset=utf-8')
			->withHeader('Cache-Control', 'no-store')
			->withBody(Body::fromString(CustomDomains::token($host)));
	}

	/**
	 * Null: the route is written in code.
	 */
	#[Override]
	public static function routesVersion(): ?string
	{
		return null;
	}

	#[Override]
	public static function registerRoutes(Router $router): void
	{
		$router
			->get(CustomDomains::WELL_KNOWN_PATH, static fn (RouteInfo $ri): Response => self::answer($ri->getContext()))
			->name(self::ROUTE);
	}
}
