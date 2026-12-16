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

namespace OZONE\Tests\CRUD;

use Gobl\CRUD\Exceptions\CRUDException;
use Gobl\ORM\ORMEntity;
use Override;
use OZONE\Core\CRUD\RowWriter;
use OZONE\Core\Db\OZFilesQuery;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\NotFoundException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class RowWriterTest.
 *
 * A row and its relatives written with no request, through what a REST request writes through:
 * the relatives linked to the row, a refused relative leaving no row, and an update of a row that is
 * not there refused. Against a served project, and the rules a project's tables add, see
 * tests/Integration/REST/RESTRelationWritesTest.php.
 *
 * @internal
 */
#[CoversClass(RowWriter::class)]
final class RowWriterTest extends TestCase
{
	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		db()->executeMulti(db()->getGenerator()->buildDatabase());
	}

	public function testARowIsCreatedWithItsRelatives(): void
	{
		$writer = self::writer();
		$source = $writer->create(self::file('source') + [
			'clones' => [self::file('clone-a')],
		]);
		$id     = (string) $source->toArray()['file_id'];

		$clones = new OZFilesQuery()->whereCloneIdIs($id)->find()->fetchAllClass();

		self::assertSame(['clone-a'], \array_map(static fn (ORMEntity $f): mixed => $f->toArray()['file_name'], $clones));
	}

	/**
	 * The rules a request meets: several rows of one table created through a relation are a bulk
	 * create, which nothing opens by default, and nothing is written.
	 */
	public function testTheRulesOfARequestApply(): void
	{
		try {
			self::writer()->create(self::file('bulk-source') + [
				'clones' => [self::file('clone-c'), self::file('clone-d')],
			]);
			self::fail('A bulk create nothing opened was written.');
		} catch (CRUDException $e) {
			self::assertSame('CREATE_BULK_REFUSED', $e->getMessage());
		}

		self::assertNull(new OZFilesQuery()->whereNameIs('bulk-source')->find()->fetchClass());
	}

	public function testARefusedRelativeLeavesNoRow(): void
	{
		try {
			self::writer()->create(self::file('left-out') + ['clones' => 'not a list']);
			self::fail('A malformed relative was written.');
		} catch (InvalidFormException $e) {
			self::assertSame('OZ_RELATION_IS_PAGINATED_ARRAY_OF_ARRAY_EXPECTED', $e->getMessage());
		}

		self::assertNull(new OZFilesQuery()->whereNameIs('left-out')->find()->fetchClass());
	}

	public function testARowIsUpdatedByItsFilters(): void
	{
		$writer  = self::writer();
		$file    = $writer->create(self::file('before'));
		$updated = $writer->update($file->toIdentityFilters(), ['name' => 'after']);

		self::assertSame('after', $updated->toArray()['file_name']);

		$this->expectException(NotFoundException::class);

		$writer->update([['id', 'eq', '999999999']], ['name' => 'nowhere']);
	}

	private static function writer(): RowWriter
	{
		return new RowWriter(db()->getTableOrFail('oz_files'));
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function file(string $name): array
	{
		return [
			'key'       => \str_repeat('k', 16),
			'ref'       => 'ref-' . $name,
			'storage'   => 'private',
			'size'      => 10,
			'kind'      => 'image',
			'mime'      => 'text/plain',
			'extension' => 'txt',
			'name'      => $name,
			'real_name' => $name . '.txt',
		];
	}
}
