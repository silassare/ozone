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

namespace OZONE\Tests\Columns;

use Gobl\DBAL\Types\Exceptions\TypesException;
use Gobl\DBAL\Types\Exceptions\TypesInvalidValueException;
use OZONE\Core\Columns\Types\TypeDuration;
use OZONE\Core\Forms\Field;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class TypeDurationTest.
 *
 * @internal
 */
#[CoversClass(TypeDuration::class)]
final class TypeDurationTest extends TestCase
{
	public function testADurationIsWholeSeconds(): void
	{
		self::assertSame(5400, new TypeDuration()->validate('5400')->getCleanValue());
		self::assertSame(0, new TypeDuration()->validate(0)->getCleanValue());

		foreach ([-1, 'an hour', 1.5] as $value) {
			self::assertSame('OZ_FIELD_DURATION_INVALID', self::refusal(new TypeDuration(), $value));
		}
	}

	public function testItsBoundsAreSaid(): void
	{
		$type = new TypeDuration()->min(60)->max(3600);

		self::assertSame(60, $type->validate(60)->getCleanValue());
		self::assertSame('OZ_FIELD_DURATION_TOO_SHORT', self::refusal($type, 59));
		self::assertSame('OZ_FIELD_DURATION_TOO_LONG', self::refusal($type, 3601));
	}

	public function testBoundsThatCannotHoldAreRefused(): void
	{
		$this->expectException(TypesException::class);

		new TypeDuration()->max(60)->min(120);
	}

	public function testTheUnitsOfferedAreKeptLargestFirstAndAreNoRule(): void
	{
		$type = new TypeDuration()->units(['m', 'h']);

		self::assertSame(['h', 'm'], $type->getOption('units'));
		// Seconds an API client sends are seconds, whatever a control offers.
		self::assertSame(90, $type->validate(90)->getCleanValue());
	}

	public function testAUnitIsOneOfFour(): void
	{
		$this->expectException(TypesException::class);

		new TypeDuration()->units(['w']);
	}

	public function testADiscoveredFormIsToldItsOptions(): void
	{
		$sent = Field::frontendType(new TypeDuration()->min(60)->max(86400)->units(['h', 'd']));

		self::assertSame('duration', $sent['type']);
		self::assertSame([60, 86400, ['d', 'h']], [$sent['min'], $sent['max'], $sent['units']]);
	}

	private static function refusal(TypeDuration $type, mixed $value): string
	{
		try {
			$type->validate($value);
		} catch (TypesInvalidValueException $e) {
			return $e->getMessage();
		}

		self::fail(\sprintf('%s was accepted.', \json_encode($value)));
	}
}
