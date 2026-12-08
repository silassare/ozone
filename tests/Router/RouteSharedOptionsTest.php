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

use Override;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Forms\Form;
use OZONE\Core\Forms\FormDataClean;
use OZONE\Core\Forms\FormDiscoveryRouteInterceptor;
use OZONE\Core\Forms\Resume\AbstractResumableFormProvider;
use OZONE\Core\Forms\Resume\FormResumeProgress;
use OZONE\Core\Http\Enums\RequestScope;
use OZONE\Core\Http\Response;
use OZONE\Core\Router\Enums\RouteFormDocPolicy;
use OZONE\Core\Router\Interfaces\RouteInterceptorInterface;
use OZONE\Core\Router\ResolvedRouteOptions;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;
use OZONE\Core\Router\RouteSharedOptions;
use OZONE\Tests\TestUtils;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class RouteSharedOptionsTest.
 *
 * Tests for runtime behaviour of {@see RouteSharedOptions},
 * specifically the bundle assembly in {@see RouteSharedOptions::getFormBundle()}.
 *
 * @internal
 */
#[CoversClass(ResolvedRouteOptions::class)]
#[CoversClass(RouteSharedOptions::class)]
final class RouteSharedOptionsTest extends TestCase
{
	public function testGetFormBundleReturnsNullWithNoForm(): void
	{
		$router = TestUtils::router();
		$route  = TestUtils::route($router, 'foo');
		$ri     = new RouteInfo(context(), $route, []);

		self::assertNull($route->getOptions()->getFormBundle($ri));
	}

	public function testGetFormBundleSetsSubmitToFromRequest(): void
	{
		$router = TestUtils::router();
		$form   = new Form();
		$form->field('name')->required(true);

		$router->post('/bundle-test', static fn () => null)
			->name('bundle.test')
			->form($form);

		$route  = TestUtils::route($router, 'bundle.test');
		$ri     = new RouteInfo(context(), $route, []);
		$bundle = $route->getOptions()->getFormBundle($ri);

		self::assertNotNull($bundle);
		self::assertNotNull($bundle->getSubmitTo());
		self::assertSame(
			(string) context()->getRequest()->getUri(),
			(string) $bundle->getSubmitTo()
		);
	}

	public function testGetFormBundleSetsMethodFromRequest(): void
	{
		$router = TestUtils::router();
		$form   = new Form();
		$form->field('name')->required(true);

		$router->post('/bundle-method-test', static fn () => null)
			->name('bundle.method.test')
			->form($form);

		$route  = TestUtils::route($router, 'bundle.method.test');
		$ri     = new RouteInfo(context(), $route, []);
		$bundle = $route->getOptions()->getFormBundle($ri);

		self::assertNotNull($bundle);
		self::assertSame(context()->getRequest()->getMethod(), $bundle->getMethod());
	}

	// -----------------------------------------------------------------------
	// getFormDeclaration() / form(string)
	// -----------------------------------------------------------------------

	public function testGetFormDeclarationIsNullByDefault(): void
	{
		$router = TestUtils::router();
		$route  = TestUtils::route($router, 'foo');

		self::assertNull($route->getOptions()->getFormDeclaration());
	}

	public function testGetFormDeclarationReturnsSetDeclaration(): void
	{
		$router = TestUtils::router();
		$form   = new Form();

		$router->get('/decl-test', static fn () => null)
			->name('decl.test')
			->form($form);

		$route = TestUtils::route($router, 'decl.test');

		self::assertNotNull($route->getOptions()->getFormDeclaration());
	}

	public function testFormWithProviderClassStringCreatesDynamicDeclaration(): void
	{
		$router = TestUtils::router();

		$router->post('/provider-test', static fn () => null)
			->name('provider.test')
			->form(StubSharedOptionsProvider::class);

		$route = TestUtils::route($router, 'provider.test');
		$decl  = $route->getOptions()->getFormDeclaration();

		self::assertNotNull($decl);
		self::assertSame(RouteFormDocPolicy::DYNAMIC, $decl->getPolicy());
		self::assertSame(StubSharedOptionsProvider::class, $decl->getProviderClass());
	}

	public function testFormWithProviderClassReturnsNullFromGetFormBundle(): void
	{
		$router = TestUtils::router();

		$router->post('/provider-bundle-test', static fn () => null)
			->name('provider.bundle.test')
			->form(StubSharedOptionsProvider::class);

		$route = TestUtils::route($router, 'provider.bundle.test');
		$ri    = new RouteInfo(context(), $route, []);

		// Provider declarations bypass the normal bundle path — getFormBundle() returns null.
		self::assertNull($route->getOptions()->getFormBundle($ri));
	}

	// -----------------------------------------------------------------------
	// interceptor() / getInterceptors()
	// -----------------------------------------------------------------------

	public function testGetInterceptorsAlwaysIncludesFormDiscoveryInterceptor(): void
	{
		$router = TestUtils::router();
		$route  = TestUtils::route($router, 'foo');
		$name   = FormDiscoveryRouteInterceptor::getName();

		$interceptors = $route->getOptions()->getInterceptors();

		self::assertArrayHasKey($name, $interceptors);
		self::assertSame(FormDiscoveryRouteInterceptor::class, $interceptors[$name]);
	}

	public function testInterceptorMethodAddsCustomInterceptor(): void
	{
		$router = new Router();
		$router->get('/intercept-test', static fn () => null)
			->name('intercept.test')
			->interceptor(StubSharedOptionsInterceptor::class);

		$route        = TestUtils::route($router, 'intercept.test');
		$interceptors = $route->getOptions()->getInterceptors();
		$name         = StubSharedOptionsInterceptor::getName();

		self::assertArrayHasKey($name, $interceptors);
		self::assertSame(StubSharedOptionsInterceptor::class, $interceptors[$name]);
	}

	public function testInterceptorMethodThrowsForNonExistentClass(): void
	{
		$this->expectException(RuntimeException::class);

		/** @var class-string<RouteInterceptorInterface> $missing a class that is not there at all */
		$missing = 'OZONE\NonExistent\SomeInterceptor';

		$router = new Router();
		$router->get('/bad-intercept', static fn () => null)
			->interceptor($missing);
	}

	public function testInterceptorMethodThrowsForNonInterceptorClass(): void
	{
		$this->expectException(RuntimeException::class);

		/** @var class-string<RouteInterceptorInterface> $not_one a real class that is not an interceptor */
		$not_one = StubSharedOptionsProvider::class;

		$router = new Router();
		$router->get('/bad-intercept2', static fn () => null)
			->interceptor($not_one);
	}

	public function testGetInterceptorsFromParentAreInheritedByChildRoute(): void
	{
		$router = new Router();
		$router->group('/parent', static function (Router $router): void {
			$router->get('/child', static fn () => null)
				->name('child');
		})
			->name('parent')
			->interceptor(StubSharedOptionsInterceptor::class);

		$route        = TestUtils::route($router, 'parent.child');
		$interceptors = $route->getOptions()->getInterceptors();
		$name         = StubSharedOptionsInterceptor::getName();

		self::assertArrayHasKey($name, $interceptors);
	}

	public function testAddingDuplicateInterceptorByNameKeepsLatestDefinition(): void
	{
		$router = new Router();
		$router->get('/dedup', static fn () => null)
			->name('dedup.test')
			->interceptor(StubSharedOptionsInterceptor::class)
			->interceptor(StubSharedOptionsInterceptor::class);

		$route        = TestUtils::route($router, 'dedup.test');
		$interceptors = $route->getOptions()->getInterceptors();
		$name         = StubSharedOptionsInterceptor::getName();

		// Same name — only one entry should be present (last write wins in the map).
		self::assertCount(1, \array_filter($interceptors, static fn ($v) => StubSharedOptionsInterceptor::class === $v));
	}

	// -----------------------------------------------------------------------
	// resolved()
	// -----------------------------------------------------------------------

	public function testResolvedMergesGroupOptionsOutermostFirst(): void
	{
		$group_mdl = static fn () => null;
		$route_mdl = static fn () => null;

		$router = new Router();
		$router->group('/items', static function (Router $router) use ($route_mdl): void {
			$router->get('/:id/:slug', static fn () => null)
				->name('get')
				->param('slug', '[a-z-]+')
				->withAdminRole()
				->withCSRF(RequestScope::STATE)
				->middleware($route_mdl);
		})
			->name('items')
			->param('id', '[0-9]+')
			->withAuthenticatedUser()
			->withoutCSRF()
			->resumable(RequestScope::STATE, 60)
			->middleware($group_mdl);

		$resolved = TestUtils::route($router, 'items.get')->getOptions()->resolved();

		self::assertSame(['id' => '[0-9]+', 'slug' => '[a-z-]+'], $resolved->params);
		self::assertSame([$group_mdl, $route_mdl], $resolved->middlewares);
		self::assertSame(
			['authenticated_user', 'role', 'csrf'],
			\array_column($resolved->guard_descriptors, 'type')
		);
		self::assertSame(RequestScope::STATE, $resolved->csrf_scope);
		// The route's withCSRF() overrides the group's withoutCSRF().
		self::assertFalse($resolved->csrf_disabled);
		self::assertSame([RequestScope::STATE, 60], $resolved->resume_config);
		self::assertTrue($resolved->hasResumeSupport());
	}

	public function testResolvedIsCachedUntilAnOptionChanges(): void
	{
		$router = new Router();
		$group  = $router->group('/cached', static function (Router $router): void {
			$router->get('/child', static fn () => null)->name('child');
		})->name('cached');

		$options = TestUtils::route($router, 'cached.child')->getOptions();
		$first   = $options->resolved();

		self::assertSame($first, $options->resolved());
		self::assertSame([], $first->middlewares);

		// A group change made after the route was resolved reaches the route.
		$mdl = static fn () => null;
		$group->middleware($mdl);

		$second = $options->resolved();

		self::assertNotSame($first, $second);
		self::assertSame([$mdl], $second->middlewares);
		self::assertSame([$mdl], $options->getMiddlewares());
	}

	public function testAPriorityChangeBumpsTheRevisionLikeAnyOtherOption(): void
	{
		$router  = new Router();
		$options = $router->get('/prioritized', static fn () => null);
		$first   = $options->resolved();

		$options->priority(3);

		// Nothing resolved reads the priority today: the rebuild is what shows the revision moved.
		self::assertNotSame($first, $options->resolved());
		self::assertSame(3, $options->getPriority(true));
	}

	public function testASignInRouteIsTheInnermostLevelsThatNamesOne(): void
	{
		$router = new Router();

		$router->group('/members', static function (Router $router): void {
			$router->get('/profile', static fn () => null)->name('profile');
			$router->get('/billing', static fn () => null)
				->name('billing')
				->signInRoute('billing:sign-in');
		})
			->name('members')
			->signInRoute('members:sign-in');
		$router->get('/public', static fn () => null)->name('public');

		self::assertSame('members:sign-in', TestUtils::route($router, 'members.profile')->getOptions()->getSignInRoute());
		self::assertSame('billing:sign-in', TestUtils::route($router, 'members.billing')->getOptions()->getSignInRoute());
		// None named: the project's, which the guard reads from its settings.
		self::assertNull(TestUtils::route($router, 'public')->getOptions()->getSignInRoute());
	}

	public function testASignInBaseIsTheInnermostLevelsThatNamesOne(): void
	{
		$router = new Router();

		$router->group('/admin', static function (Router $router): void {
			$router->get('/orders', static fn () => null)->name('orders');
			$router->get('/tools', static fn () => null)->name('tools')->signInBase('/admin/tools/');
		})
			->name('admin')
			->signInBase('/admin');
		$router->get('/public', static fn () => null)->name('public');

		self::assertSame('/admin', TestUtils::route($router, 'admin.orders')->getOptions()->getSignInBase());
		// Written without its trailing slash.
		self::assertSame('/admin/tools', TestUtils::route($router, 'admin.tools')->getOptions()->getSignInBase());
		// None named: the scope's own path alone is left out.
		self::assertSame('', TestUtils::route($router, 'public')->getOptions()->getSignInBase());
	}
}

/**
 * Minimal provider stub for use in RouteSharedOptionsTest.
 *
 * @internal
 */
final class StubSharedOptionsProvider extends AbstractResumableFormProvider
{
	#[Override]
	public static function getName(): string
	{
		return 'test:shared-options-stub';
	}

	#[Override]
	public function nextStep(FormDataClean $cleaned_fd, FormResumeProgress $progress): ?Form
	{
		return null;
	}
}

/**
 * Minimal interceptor stub for use in RouteSharedOptionsTest.
 *
 * @internal
 */
final class StubSharedOptionsInterceptor implements RouteInterceptorInterface
{
	public function __construct(private readonly RouteInfo $ri) {}

	#[Override]
	public static function getName(): string
	{
		return 'stub-shared-options-interceptor';
	}

	#[Override]
	public static function getPriority(): int
	{
		return 5;
	}

	#[Override]
	public function shouldIntercept(): bool
	{
		// Never intercepts, and answers from what it was built with: a stub that ignored its
		// RouteInfo would not be an interceptor.
		return !($this->ri instanceof RouteInfo);
	}

	#[Override]
	public function handle(): Response
	{
		return new Response();
	}

	#[Override]
	public static function instance(RouteInfo $ri): static
	{
		return new self($ri);
	}
}
