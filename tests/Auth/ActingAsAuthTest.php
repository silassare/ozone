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

namespace OZONE\Tests\Auth;

use Override;
use OZONE\Core\Access\Services\AccessRightsService;
use OZONE\Core\App\Context;
use OZONE\Core\App\Settings;
use OZONE\Core\Auth\ActingAs;
use OZONE\Core\Auth\AnonymousAuthUser;
use OZONE\Core\Auth\Enums\AuthenticationMethodScheme;
use OZONE\Core\Auth\Interfaces\AccountServiceInterface;
use OZONE\Core\Auth\Methods\ActingAsAuth;
use OZONE\Core\Auth\Methods\BearerAuth;
use OZONE\Core\Auth\Providers\ActingAsAuthorizationProvider;
use OZONE\Core\Auth\Providers\AuthUserAuthorizationProvider;
use OZONE\Core\Auth\Services\AccountRecovery;
use OZONE\Core\Auth\Services\AuthorizationService;
use OZONE\Core\Auth\Services\EmailOwnershipVerificationService;
use OZONE\Core\Auth\Services\Login;
use OZONE\Core\Auth\Services\Logout;
use OZONE\Core\Auth\Services\Passkeys;
use OZONE\Core\Auth\Services\Password;
use OZONE\Core\Auth\Services\PhoneOwnershipVerificationService;
use OZONE\Core\Auth\Services\Sessions;
use OZONE\Core\Auth\Services\SignUp;
use OZONE\Core\Auth\Services\TNet;
use OZONE\Core\Auth\Services\TwoFactorSetup;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Http\HTTPEnvironment;
use OZONE\Core\Router\Interfaces\RouteProviderInterface;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Class ActingAsAuthTest.
 *
 * An authentication as another user is refused on the routes of an account service, where the
 * request is authenticated and whatever the route lists; and is granted from a signed-in session
 * only. The whole flow, against a served project, is tests/Integration/Auth/ActingAsTest.php.
 *
 * @internal
 */
#[CoversClass(ActingAs::class)]
#[CoversClass(ActingAsAuth::class)]
final class ActingAsAuthTest extends TestCase
{
	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		db()->executeMulti(db()->getGenerator()->buildDatabase());
	}

	public function testAnAccountRouteRefusesItBeforeAnythingIsLookedUp(): void
	{
		$caught = $this->authenticate(ActingAsAccountStub::class);

		self::assertInstanceOf(ForbiddenException::class, $caught);
		self::assertSame('OZ_AUTH_ACTING_AS_REFUSED', $caught->getMessage());
	}

	/**
	 * On any other route the token is looked up, and an unknown one is refused for being unknown.
	 */
	public function testAnotherRouteLooksTheTokenUp(): void
	{
		$caught = $this->authenticate(ActingAsPlainStub::class);

		self::assertInstanceOf(ForbiddenException::class, $caught);
		self::assertNotSame('OZ_AUTH_ACTING_AS_REFUSED', $caught->getMessage());
	}

	/**
	 * Every account service OZone maps declares itself one; reading who is signed in is not one.
	 */
	public function testOZonesAccountServicesAreDeclared(): void
	{
		foreach (
			[
				Login::class, Logout::class, SignUp::class, Password::class, TwoFactorSetup::class, Sessions::class,
				Passkeys::class, AccountRecovery::class, AuthorizationService::class, AccessRightsService::class,
				EmailOwnershipVerificationService::class, PhoneOwnershipVerificationService::class,
			] as $service
		) {
			self::assertTrue(\is_subclass_of($service, AccountServiceInterface::class), $service);
		}

		self::assertFalse(\is_subclass_of(TNet::class, AccountServiceInterface::class));
	}

	/**
	 * Off by default: no method list holds it.
	 */
	public function testNoMethodListHoldsItByDefault(): void
	{
		foreach (['OZ_AUTH_API_AUTH_METHODS', 'OZ_AUTH_WEB_AUTH_METHODS'] as $key) {
			self::assertNotContains(AuthenticationMethodScheme::ACTING_AS, Settings::get('oz.auth', $key));
		}
	}

	public function testItIsGrantedFromASignedInSessionOnly(): void
	{
		$this->expectException(ForbiddenException::class);

		ActingAs::grant(
			new Context(HTTPEnvironment::mock([]), null, Context::root()),
			new AnonymousAuthUser(),
			'https://preview.example.com'
		);
	}

	/**
	 * Its token is no bearer token: a user's authorization only is.
	 */
	public function testItsProviderIsNotAUsersAuthorization(): void
	{
		self::assertNotSame(ActingAsAuthorizationProvider::NAME, AuthUserAuthorizationProvider::NAME);
		self::assertSame(ActingAsAuthorizationProvider::class, Settings::get('oz.auth.providers', ActingAsAuthorizationProvider::NAME));
		self::assertSame(BearerAuth::class, Settings::get('oz.auth.methods', 'Bearer'));
	}

	/**
	 * What authenticating a request with a token at the route of a provider throws.
	 *
	 * @param class-string<RouteProviderInterface> $provider
	 */
	private function authenticate(string $provider): ?Throwable
	{
		$router = new Router();
		$router->registerProviders([$provider => true]);

		$header  = 'HTTP_' . \strtoupper(\str_replace('-', '_', ActingAsAuth::headerName()));
		$context = new Context(HTTPEnvironment::mock([$header => \str_repeat('a', 64)]), null, Context::root());
		$route   = $router->getRoute('test:acting-as');

		self::assertNotNull($route);

		$ri = new RouteInfo($context, $route, []);

		try {
			$context->authState()->authenticate($ri);
		} catch (Throwable $t) {
			return $t;
		}

		return null;
	}
}

/**
 * An account service's route.
 *
 * @internal
 */
final class ActingAsAccountStub implements AccountServiceInterface, RouteProviderInterface
{
	#[Override]
	public static function registerRoutes(Router $router): void
	{
		$router->get('/test-acting-as', static fn () => null)
			->name('test:acting-as')
			->withAuthentication(AuthenticationMethodScheme::ACTING_AS);
	}

	#[Override]
	public static function routesVersion(): ?string
	{
		return null;
	}
}

/**
 * Any other route.
 *
 * @internal
 */
final class ActingAsPlainStub implements RouteProviderInterface
{
	#[Override]
	public static function registerRoutes(Router $router): void
	{
		$router->get('/test-acting-as', static fn () => null)
			->name('test:acting-as')
			->withAuthentication(AuthenticationMethodScheme::ACTING_AS);
	}

	#[Override]
	public static function routesVersion(): ?string
	{
		return null;
	}
}
