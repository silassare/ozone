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

namespace OZONE\Tests\Cli;

use OZONE\Core\Cli\Utils\ServiceGenerator;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\REST\Enums\RESTFulAction;
use OZONE\Core\REST\RESTFulService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Class ServiceGeneratorTest.
 *
 * @internal
 */
#[CoversClass(ServiceGenerator::class)]
final class ServiceGeneratorTest extends TestCase
{
	#[DataProvider('provideNamesAServiceAfterItsBasePathCases')]
	public function testNamesAServiceAfterItsBasePath(string $path, string $name): void
	{
		self::assertSame($name, ServiceGenerator::defaultName($path));
		self::assertMatchesRegularExpression(RESTFulService::SERVICE_NAME_REG, $name);
	}

	/**
	 * Listed actions on, every other one off; none listed, the base declares nothing and the service
	 * answers every action, as before.
	 */
	public function testTheBaseSwitchesTheActionsListed(): void
	{
		$listed = self::base([RESTFulAction::GET_ALL, 'get_one']);

		self::assertStringContainsString('protected static array $available_actions = [', $listed);
		self::assertStringContainsString("'get_all' => true,", $listed);
		self::assertStringContainsString("'get_one' => true,", $listed);
		self::assertStringContainsString("'create_one' => false,", $listed);
		self::assertSame(\count(RESTFulAction::cases()), \substr_count($listed, "' => "));

		self::assertStringNotContainsString('$available_actions', self::base(null));
	}

	public function testAnUnknownActionIsRefused(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('"get_everything" is no action');

		self::base(['get_everything']);
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function provideNamesAServiceAfterItsBasePathCases(): iterable
	{
		return [
			'one segment'   => ['/countries', 'countries'],
			'nested'        => ['/shop/orders', 'shop.orders'],
			'with a dash'   => ['/order-items', 'order_items'],
			'in capitals'   => ['/Shop/Order-Items/', 'shop.order_items'],
		];
	}

	/**
	 * @param null|list<RESTFulAction|string> $actions
	 */
	private static function base(?array $actions): string
	{
		return new ServiceGenerator(db())->baseContent(
			db()->getTableOrFail('oz_countries'),
			'App\\Services',
			'CountriesService',
			'/countries',
			'countries',
			'',
			null,
			$actions
		);
	}
}
