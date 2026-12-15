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

use Gobl\DBAL\Builders\TableBuilder;
use Gobl\DBAL\Db;
use Gobl\DBAL\DbConfig;
use Gobl\DBAL\Table;
use Override;
use OZONE\Core\App\Context;
use OZONE\Core\Columns\ServerFilled;
use OZONE\Core\Forms\Field;
use OZONE\Core\Forms\Form;
use OZONE\Core\Http\HTTPEnvironment;
use OZONE\Core\OZone;
use OZONE\Core\REST\Enums\RESTFulAction;
use OZONE\Core\REST\RESTFulService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Class ServerFilledTest.
 *
 * A column the server fills is left out of a create form, required as it is in the schema, and
 * stays in an update form.
 *
 * The suite's own root context is saved and restored around each case, as in RequestIsolationTest.
 *
 * @internal
 */
#[CoversClass(ServerFilled::class)]
final class ServerFilledTest extends TestCase
{
	/** @var array<string, null|Context> */
	private array $saved = [];

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		foreach (['root_context', 'current_context'] as $name) {
			$this->saved[$name] = new ReflectionClass(Context::class)->getProperty($name)->getValue();
		}
	}

	#[Override]
	protected function tearDown(): void
	{
		foreach ($this->saved as $name => $value) {
			new ReflectionClass(Context::class)->getProperty($name)->setValue(null, $value);
		}

		parent::tearDown();
	}

	public function testAServerFilledColumnIsMarked(): void
	{
		self::assertSame(['created_by'], ServerFilled::of(self::table()));
	}

	public function testACreateFormLeavesItOut(): void
	{
		OZone::endRequest();

		$context = new Context(HTTPEnvironment::mock(['REQUEST_METHOD' => 'POST']));
		$table   = self::table();

		self::assertSame(['title'], self::names(RESTFulService::writeForm($table, RESTFulAction::CREATE_ONE, $context)));
		self::assertSame(['title', 'created_by'], self::names(RESTFulService::writeForm($table, RESTFulAction::UPDATE_ONE, $context)));
	}

	/**
	 * @return list<string>
	 */
	private static function names(?Form $form): array
	{
		self::assertNotNull($form);

		return \array_values(\array_map(static fn (Field $f): string => $f->getName(), $form->getFields()));
	}

	private static function table(): Table
	{
		$db = Db::newInstanceOf('sqlite', new DbConfig([
			'db_table_prefix' => 'sf',
			'db_host'         => ':memory:',
			'db_charset'      => 'utf8',
			'db_collate'      => 'utf8',
		]));

		$db->ns('ServerFilledTest')->table('notes', static function (TableBuilder $t): void {
			$t->id();
			$t->string('title');
			$t->int('created_by')->setMetaKey(ServerFilled::META, true);
		});

		return $db->lock()->getTableOrFail('notes');
	}
}
