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

namespace OZONE\Tests\Forms;

use Gobl\DBAL\Types\TypeDate;
use Gobl\DBAL\Types\TypeString;
use OZONE\Core\Columns\Types\TypeColor;
use OZONE\Core\Columns\Types\TypeDateRange;
use OZONE\Core\Columns\Types\TypeDuration;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Forms\Field;
use OZONE\Core\Forms\Form;
use OZONE\Core\Forms\FormData;
use OZONE\Core\Forms\Traits\FieldContainerHelpersTrait;
use OZONE\Core\Forms\TypesSwitcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;
use TypeError;

/**
 * Class FieldContainerHelpersTest.
 *
 * Tests for the typed field helpers: they return the {@see Field}
 * and reach the type through {@see Field::configureType()}.
 *
 * @internal
 */
#[CoversClass(Field::class)]
#[CoversTrait(FieldContainerHelpersTrait::class)]
final class FieldContainerHelpersTest extends TestCase
{
	public function testHelperReturnsTheRegisteredField(): void
	{
		$form  = new Form();
		$field = $form->string('name', true);

		self::assertSame($form->getField('name'), $field);
		self::assertTrue($field->isRequired());
		self::assertInstanceOf(TypeString::class, $field->getType());
	}

	public function testTheNewTypesHaveTheirHelpers(): void
	{
		$form = new Form();

		self::assertInstanceOf(TypeColor::class, $form->color('accent')->getType());
		self::assertInstanceOf(TypeDuration::class, $form->duration('delay')->getType());
		self::assertInstanceOf(TypeDateRange::class, $form->dateRange('stay')->getType());
	}

	public function testAFieldsFrontKindIsSentAndItsConfirmationKeepsIt(): void
	{
		$form  = new Form();
		$field = $form->map('icon')->doubleCheck()->front('icon');

		self::assertSame('icon', $field->toArray()['front']);
		self::assertSame('icon', $form->getField('icon_confirm')?->getFront());
		self::assertNull($form->string('name')->toArray()['front']);

		$this->expectException(RuntimeException::class);

		$field->front('an icon');
	}

	public function testFieldLevelConfigChainsFromHelper(): void
	{
		$form = new Form();
		$form->string('name')->label('Full name')->hidden();

		$field = $form->getField('name');

		self::assertNotNull($field);
		self::assertTrue($field->isHidden());
		self::assertNotNull($field->getLabel());
	}

	public function testConfigureTypeMutatesTheFieldType(): void
	{
		$form = new Form();
		$form->string('name', true)
			->configureType(static fn (TypeString $t) => $t->min(2)->max(5));

		self::assertSame('Bob', $form->validate(new FormData(['name' => 'Bob']))->get('name'));

		$this->expectException(InvalidFormException::class);

		$form->validate(new FormData(['name' => 'far too long']));
	}

	public function testConfigureTypeWithMismatchedTypeFails(): void
	{
		$this->expectException(TypeError::class);

		new Form()->int('age')->configureType(static fn (TypeString $t) => $t);
	}

	public function testConfigureTypeReachesTypesSwitcher(): void
	{
		$field = new Form()->switcher('doc')
			->configureType(static fn (TypesSwitcher $s) => $s->otherwise(new TypeString()));

		self::assertInstanceOf(TypesSwitcher::class, $field->getType());
	}

	public function testTimestampHelperSetsTimestampFormat(): void
	{
		$type = new Form()->timestamp('at')->getType();

		self::assertInstanceOf(TypeDate::class, $type);
		self::assertSame('timestamp', $type->getOption('format'));
	}
}
