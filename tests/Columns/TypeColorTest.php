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
use OZONE\Core\Columns\Types\TypeColor;
use OZONE\Core\Forms\Field;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class TypeColorTest.
 *
 * @internal
 */
#[CoversClass(TypeColor::class)]
final class TypeColorTest extends TestCase
{
	public function testAColorIsKeptInLowerCase(): void
	{
		self::assertSame('#ff6f00', new TypeColor()->validate(' #FF6F00 ')->getCleanValue());
	}

	public function testAnAlphaIsRefusedUnlessAllowed(): void
	{
		self::assertSame('#ff6f0080', new TypeColor()->alpha()->validate('#FF6F0080')->getCleanValue());

		self::assertSame('OZ_FIELD_COLOR_INVALID', self::refusal(new TypeColor(), '#ff6f0080'));
	}

	public function testWhatIsNotAColorIsRefused(): void
	{
		foreach (['#fff', 'ff6f00', '#gg6f00', 'orange', '#ff6f00ff00'] as $value) {
			self::assertSame('OZ_FIELD_COLOR_INVALID', self::refusal(new TypeColor()->alpha(), $value), $value);
		}
	}

	public function testAPaletteAcceptsOnlyItsColors(): void
	{
		$type = new TypeColor()->palette(['#FF6F00', '#3950e6']);

		self::assertSame(['#ff6f00', '#3950e6'], $type->getOption('palette'));
		self::assertSame('#3950e6', $type->validate('#3950E6')->getCleanValue());
		self::assertSame('OZ_FIELD_COLOR_NOT_ALLOWED', self::refusal($type, '#000000'));
	}

	public function testAPaletteListsColorsOnly(): void
	{
		$this->expectException(TypesException::class);

		new TypeColor()->palette(['orange']);
	}

	public function testAColorOfAPaletteMayCarryALabel(): void
	{
		$teal = ['color' => '#1c7f84', 'label' => ['text' => 'TEAL', 'data' => []]];
		$type = new TypeColor()->palette([
			['color' => '#1C7F84', 'label' => 'TEAL'],
			['color' => '#3950e6'],
			'#ff6f00',
			'#1c7f84',
		]);

		self::assertSame([$teal, '#3950e6', '#ff6f00'], $type->getOption('palette'));
		self::assertSame(['#1c7f84', '#3950e6', '#ff6f00'], $type->colors());
		self::assertSame('#1c7f84', $type->validate('#1C7F84')->getCleanValue());
		self::assertSame('OZ_FIELD_COLOR_NOT_ALLOWED', self::refusal($type, '#000000'));

		// Read back from what it exports, as a schema is.
		self::assertSame($type->toArray(), TypeColor::getInstance($type->toArray())->toArray());
		self::assertSame([$teal, '#3950e6', '#ff6f00'], Field::frontendType($type)['palette']);
	}

	public function testALabelThatIsNoTextIsRefused(): void
	{
		$this->expectException(TypesException::class);

		// Read from a schema's JSON, which no type checks.
		TypeColor::getInstance(['palette' => [['color' => '#1c7f84', 'label' => ['data' => []]]]]);
	}

	public function testNullableAcceptsNull(): void
	{
		self::assertNull(new TypeColor()->nullable()->validate(null)->getCleanValue());
	}

	public function testADiscoveredFormIsToldItsOptions(): void
	{
		$sent = Field::frontendType(new TypeColor()->alpha()->palette(['#ff6f00']));

		self::assertSame('color', $sent['type']);
		self::assertTrue($sent['alpha']);
		self::assertSame(['#ff6f00'], $sent['palette']);
	}

	private static function refusal(TypeColor $type, mixed $value): string
	{
		try {
			$type->validate($value);
		} catch (TypesInvalidValueException $e) {
			return $e->getMessage();
		}

		self::fail(\sprintf('%s was accepted.', \json_encode($value)));
	}
}
