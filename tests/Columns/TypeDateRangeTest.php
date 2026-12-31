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
use OZONE\Core\Columns\Types\TypeDateRange;
use OZONE\Core\Forms\Field;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class TypeDateRangeTest.
 *
 * @internal
 */
#[CoversClass(TypeDateRange::class)]
final class TypeDateRangeTest extends TestCase
{
	private const int DAY = 86400;

	public function testARangeKeepsTheTimestampsItsEndsValidatedTo(): void
	{
		$start = \strtotime('2026-03-01');
		$end   = \strtotime('2026-03-05');

		self::assertSame(
			['start' => (string) $start, 'end' => (string) $end],
			new TypeDateRange()->validate(['start' => '2026-03-01', 'end' => $end])->getCleanValue()
		);
		// As JSON too, as a query string or a form part sends it.
		self::assertSame(
			['start' => (string) $start, 'end' => (string) $start],
			new TypeDateRange()->validate('{"start":"2026-03-01","end":"2026-03-01"}')->getCleanValue()
		);
	}

	public function testTheEndIsNeverBeforeTheStart(): void
	{
		self::assertSame(
			'OZ_FIELD_DATE_RANGE_REVERSED',
			self::refusal(new TypeDateRange(), ['start' => '2026-03-05', 'end' => '2026-03-01'])
		);
	}

	public function testARangeIsTwoDates(): void
	{
		foreach ([['start' => '2026-03-01'], ['start' => 'soon', 'end' => '2026-03-01'], '[1,2]', 'x'] as $value) {
			self::assertSame('OZ_FIELD_DATE_RANGE_INVALID', self::refusal(new TypeDateRange(), $value));
		}
	}

	public function testItsBoundsAndItsSpanAreSaid(): void
	{
		$type = new TypeDateRange()->min('2026-01-01')->max('2026-12-31')->maxSpan(7 * self::DAY);

		self::assertSame(
			'OZ_FIELD_DATE_RANGE_INVALID',
			self::refusal($type, ['start' => '2025-12-31', 'end' => '2026-01-02'])
		);
		self::assertSame(
			'OZ_FIELD_DATE_RANGE_TOO_LONG',
			self::refusal($type, ['start' => '2026-03-01', 'end' => '2026-03-09'])
		);
		self::assertIsArray($type->validate(['start' => '2026-03-01', 'end' => '2026-03-08'])->getCleanValue());
	}

	public function testABoundIsADate(): void
	{
		$this->expectException(TypesException::class);

		new TypeDateRange()->min('whenever');
	}

	public function testNullableAcceptsNull(): void
	{
		self::assertNull(new TypeDateRange()->nullable()->validate(null)->getCleanValue());
		self::assertSame('OZ_FIELD_DATE_RANGE_INVALID', self::refusal(new TypeDateRange(), null));
	}

	public function testADiscoveredFormIsToldItsOptions(): void
	{
		$sent = Field::frontendType(new TypeDateRange()->min('2026-01-01')->maxSpan(self::DAY));

		self::assertSame('daterange', $sent['type']);
		self::assertSame(['2026-01-01', self::DAY], [$sent['min'], $sent['max_span']]);
	}

	private static function refusal(TypeDateRange $type, mixed $value): string
	{
		try {
			$type->validate($value);
		} catch (TypesInvalidValueException $e) {
			return $e->getMessage();
		}

		self::fail(\sprintf('%s was accepted.', \json_encode($value)));
	}
}
