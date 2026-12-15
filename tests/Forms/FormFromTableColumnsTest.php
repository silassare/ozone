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

use Gobl\DBAL\Column;
use OZONE\Core\Forms\Field;
use OZONE\Core\Forms\Form;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class FormFromTableColumnsTest.
 *
 * A table's form kept to some columns, and a partial one requiring nothing: what a write route
 * declares for a reader whose grant denies or forces some columns.
 *
 * @internal
 */
#[CoversClass(Form::class)]
final class FormFromTableColumnsTest extends TestCase
{
	public function testTheFieldsAreTheColumnsAClientMayGive(): void
	{
		$table  = db()->getTableOrFail('oz_countries');
		$names  = \array_map(static fn (Column $c): string => $c->getName(), Form::tableFieldColumns($table));
		$fields = self::names(Form::fromTable($table));

		self::assertSame($names, $fields);
		self::assertNotContains('created_at', $names);
	}

	public function testOnlyTheListedColumnsAreKept(): void
	{
		$form = Form::fromTable('oz_countries', ['name', 'cc2']);

		self::assertSame(['cc2', 'name'], self::sorted(self::names($form)));
	}

	public function testAPartialFormRequiresNothing(): void
	{
		$full    = Form::fromTable('oz_countries');
		$partial = Form::fromTable('oz_countries', null, true);

		self::assertNotSame([], \array_filter($full->getFields(), static fn (Field $f): bool => $f->isRequired()));
		self::assertSame([], \array_filter($partial->getFields(), static fn (Field $f): bool => $f->isRequired()));
	}

	/**
	 * @return list<string>
	 */
	private static function names(Form $form): array
	{
		return \array_values(\array_map(static fn (Field $f): string => $f->getName(), $form->getFields()));
	}

	/**
	 * @param list<string> $list
	 *
	 * @return list<string>
	 */
	private static function sorted(array $list): array
	{
		\sort($list);

		return $list;
	}
}
