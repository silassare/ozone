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

namespace OZONE\Tests\Router;

use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Router\Route;
use OZONE\Core\Router\Router;
use OZONE\Core\Router\RouteSearchStatus;
use OZONE\Tests\TestUtils;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class RouterTest.
 *
 * @internal
 */
#[CoversClass(Router::class)]
final class RouterTest extends TestCase
{
	public function testGetRoute(): void
	{
		$router = TestUtils::router();

		$foo = TestUtils::route($router, 'foo');
		self::assertInstanceOf(Route::class, $foo);

		$baz = TestUtils::route($router, 'bar.baz');
		self::assertInstanceOf(Route::class, $baz);

		$articlesList = TestUtils::route($router, 'articles.list');
		self::assertInstanceOf(Route::class, $articlesList);

		$articlesGetById = TestUtils::route($router, 'articles.get_by_id');
		self::assertInstanceOf(Route::class, $articlesGetById);

		$userArticlesList = TestUtils::route($router, 'users.by_id.articles');

		self::assertInstanceOf(Route::class, $userArticlesList);
	}

	public function testFind(): void
	{
		$router          = TestUtils::router();
		$articlesGetById = TestUtils::route($router, 'articles.get_by_id');

		$result = $router->find('GET', '/articles/42', true);

		self::assertSame($articlesGetById, $result->foundRoute());

		$params = $result->foundRouteParams();
		self::assertIsArray($params);
		self::assertSame('42', $params['id']);

		$userArticlesList = TestUtils::route($router, 'users.by_id.articles');
		$result           = $router->find('GET', '/users/1/articles', true);

		self::assertSame($userArticlesList, $result->foundRoute());

		$params = $result->foundRouteParams();
		self::assertIsArray($params);
		self::assertSame('1', $params['id']);

		$result = $router->find('GET', '/users/5/articles/draft', true);

		self::assertSame($userArticlesList, $result->foundRoute());

		$params = $result->foundRouteParams();
		self::assertIsArray($params);
		self::assertSame('5', $params['id']);
		self::assertSame('draft', $params['state']);
	}

	public function testAHeadRequestGoesWhereAGetWould(): void
	{
		$handler = static fn () => null;
		$router  = new Router();

		$router->get('/page', $handler)->name('page');
		$router->post('/save', $handler)->name('save');
		$router->get('/file', $handler)->name('file');
		$router->head('/file', $handler)->name('file.head');
		$router->map('*', '/any/:rest', $handler)->name('any');
		$router->get('/any/page', $handler)->name('any.page');

		$names = static fn (Router $router): array => \array_map(
			static fn (string $path): string => $router->find('HEAD', $path)->foundRoute()->getName(),
			['/page', '/file', '/any/page', '/any/other']
		);

		// A route mapped for HEAD alone answers it; one of every method takes no more of it than of GET.
		self::assertSame(['page', 'file.head', 'any.page', 'any'], $names($router));
		self::assertSame(RouteSearchStatus::METHOD_NOT_ALLOWED, $router->find('HEAD', '/save')->status());
		self::assertSame(RouteSearchStatus::NOT_FOUND, $router->find('HEAD', '/nowhere')->status());

		// The compiled table, asked as find() asks it, leaves to GET what the router does.
		$table = $router->compileTable();

		self::assertSame(RouteSearchStatus::FOUND, $table->match('HEAD', '/file')[0]);
		self::assertSame(RouteSearchStatus::METHOD_NOT_ALLOWED, $table->match('HEAD', '/any/page')[0]);
	}

	public function testMapWithExplicitRouteOptionsParent(): void
	{
		$router = new Router();

		// Register a parent route and keep its options object.
		$parent = $router->get('/items', static fn() => null)
			->name('items');

		// Register a child route with the parent options as explicit parent.
		$child = $router->map(['get'], '/:id', static fn() => null, $parent)
			->name('get_by_id');

		// Full path should be parent path + child path.
		self::assertSame('/items/:id', $child->getPath(true));

		// Full name should be parent name + child name.
		self::assertSame('items.get_by_id', $child->getName(true));

		// Route must be findable via the composed path.
		$result = $router->find('GET', '/items/42');
		self::assertSame(RouteSearchStatus::FOUND, $result->status());
		self::assertSame('/items/:id', $result->foundRoute()->getPath(true));
	}

	public function testRefusesTwoRoutesOfOneName(): void
	{
		$router = new Router();

		$router->get('/first', static fn() => null)->name('same');
		$router->post('/second', static fn() => null)->name('same');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageIsOrContains('The route name "same" is taken twice: by "/first"');

		$router->getRoutes();
	}

	public function testRefusesTwoUnnamedRoutesOfOneDefinition(): void
	{
		$router = new Router();

		$router->get('/same', static fn() => null);
		$router->get('/same', static fn() => null);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageIsOrContains(
			'Two routes not named explicitly have the same methods, host and path, "GET /same":'
				. ' one mapped by no route provider, the other by no route provider.'
		);

		$router->getRoutes();
	}

	public function testKeepsUnnamedRoutesOfOnePathApartByTheirMethodsOrHosts(): void
	{
		$router = new Router();

		$router->get('/same', static fn() => null);
		$router->post('/same', static fn() => null);
		$router->get('/same', static fn() => null)->host('a.example.com');
		$router->get('/same', static fn() => null)->host('b.example.com');

		$names = \array_map(static fn(Route $route): string => $route->getName(), $router->getRoutes());

		self::assertCount(4, \array_unique($names));
	}

	public function testAnOptionalPartOfAPathItsRequestLeavesOutGivesNoParam(): void
	{
		$router = new Router();

		$router->get('/docs[/:lang]/page/:id', static fn() => null)->name('docs.page');

		// Left out before a part that matched: absent, as it is at the end of a path, so a
		// reader's default applies rather than an empty string.
		$params = $router->find('GET', '/docs/page/7')->foundRouteParams();

		self::assertArrayNotHasKey('lang', $params);
		self::assertSame('7', $params['id']);
		self::assertNotContains(null, $params);

		$params = $router->find('GET', '/docs/fr/page/7')->foundRouteParams();

		self::assertSame(['fr', '7'], [$params['lang'], $params['id']]);
	}
}
