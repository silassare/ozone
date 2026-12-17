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

namespace OZONE\Tests\App;

use Override;
use OZONE\Core\App\Context;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\NotFoundException;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Forms\Form;
use OZONE\Core\Http\HTTPEnvironment;
use OZONE\Core\Http\Response;
use OZONE\Core\OZone;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class SubRequestToTest.
 *
 * A sub-request to a named route with the values given: checked, its form answers and the route
 * never runs; handled, the route runs with those values and nothing else of the request making it.
 *
 * @internal
 */
#[CoversClass(Context::class)]
#[CoversClass(Router::class)]
final class SubRequestToTest extends TestCase
{
	/** How many times the route ran. */
	private static int $ran = 0;

	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		$router = OZone::getApiRouter();

		if (null !== $router->getRoute('sub-to:greet')) {
			return;
		}

		$form = new Form();
		$form->field('name')->required(true);

		$router->post('/sub-to/greet', static function (RouteInfo $ri): Response {
			++self::$ran;

			return $ri->getContext()->getResponse()
				->withHeader('X-Name', (string) $ri->getCleanFormField('name'));
		})->name('sub-to:greet')
			->form($form);
	}

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		self::$ran = 0;
	}

	public function testCheckedItAnswersTheRouteFormAndRunsNothing(): void
	{
		$clean = self::caller()->subRequestTo('sub-to:greet', [], 'POST', ['name' => 'Ada', 'extra' => 1])
			->checkForm();

		self::assertSame('Ada', $clean->get('name'));
		self::assertSame(0, self::$ran, 'the route never runs');
	}

	public function testCheckedValuesThatDoNotFitAreRefused(): void
	{
		$this->expectException(InvalidFormException::class);

		try {
			// The caller's own query is not the route's: only the body given is its form.
			self::caller('?name=Bob')->subRequestTo('sub-to:greet', [], 'POST', [])->checkForm();
		} finally {
			self::assertSame(0, self::$ran);
		}
	}

	public function testAMethodTheRouteDoesNotTakeIsNoRoute(): void
	{
		$this->expectException(NotFoundException::class);

		self::caller()->subRequestTo('sub-to:greet', [], 'PUT', ['name' => 'Ada'])->checkForm();
	}

	public function testHandledTheRouteRunsWithTheValuesGivenOnly(): void
	{
		$response = self::caller('?name=Bob')->subRequestTo('sub-to:greet', [], 'POST', ['name' => 'Ada'])
			->handle()
			->getResponse();

		self::assertSame(200, $response->getStatusCode());
		self::assertSame('Ada', $response->getHeaderLine('X-Name'));
		self::assertSame(1, self::$ran);
	}

	public function testARequestIsCheckedOrHandledOnce(): void
	{
		$sub = self::caller()->subRequestTo('sub-to:greet', [], 'POST', ['name' => 'Ada']);

		$sub->checkForm();

		$this->expectException(RuntimeException::class);

		$sub->handle();
	}

	/**
	 * A request of the suite, as a sub-request of its root, not handled: the one making the call.
	 */
	private static function caller(string $query = ''): Context
	{
		return new Context(HTTPEnvironment::mock([
			'REQUEST_METHOD' => 'GET',
			'REQUEST_URI'    => '/sub-to/caller' . $query,
			'HTTP_ACCEPT'    => 'application/json',
		]), null, Context::root());
	}
}
