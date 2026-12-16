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

namespace OZONE\Tests\REST;

use Gobl\DBAL\Builders\TableBuilder;
use Gobl\DBAL\Db;
use Gobl\DBAL\DbConfig;
use Gobl\DBAL\Table;
use Gobl\ORM\ORMOptions;
use OZONE\Core\Db\OZFile;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\REST\RESTFulRelationsHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class RelationsPayloadTest.
 *
 * A payload for a relation to a private table is refused, naming the relation, before anything is
 * written: never dropped without a word. What a REST request and `RowWriter` write goes through
 * this one check.
 *
 * @internal
 */
#[CoversClass(RESTFulRelationsHelper::class)]
final class RelationsPayloadTest extends TestCase
{
	public function testAPayloadForARelationToAPrivateTableIsRefused(): void
	{
		try {
			self::process(['label' => 'x', 'secret' => ['code' => 'hidden']]);
			self::fail('A payload for a private relation was dropped without a word.');
		} catch (InvalidFormException $e) {
			self::assertSame('OZ_RELATION_NOT_WRITABLE', $e->getMessage());
			self::assertSame('secret', $e->getData()['relation'] ?? null);
		}
	}

	public function testNoPayloadForItIsNothingToRefuse(): void
	{
		$this->expectNotToPerformAssertions();

		self::process(['label' => 'x']);
	}

	/**
	 * @param array<string, mixed> $form
	 */
	private static function process(array $form): void
	{
		// The entity is not reached: the refusal comes before any write.
		new RESTFulRelationsHelper(self::notes())
			->processRelations(new OZFile(), new ORMOptions()->setFormData($form), false);
	}

	private static function notes(): Table
	{
		$db = Db::newInstanceOf('sqlite', new DbConfig([
			'db_table_prefix' => 'rp',
			'db_host'         => ':memory:',
			'db_charset'      => 'utf8',
			'db_collate'      => 'utf8',
		]));
		$ns = $db->ns('RelationsPayloadTest');

		$ns->table('secrets', static function (TableBuilder $t): void {
			$t->id();
			$t->string('code');
		});
		$ns->table('notes', static function (TableBuilder $t): void {
			$t->id();
			$t->string('label');
			$t->foreign('secret_id', 'secrets', 'id', true);

			$t->belongsTo('secret')
				->from('secrets')
				->usingColumns(['secret_id' => 'id']);
		});

		$db->getTableOrFail('secrets')->setPrivate();

		return $db->getTableOrFail('notes');
	}
}
