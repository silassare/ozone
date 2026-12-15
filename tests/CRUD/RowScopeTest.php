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

use Gobl\DBAL\Builders\TableBuilder;
use Gobl\DBAL\Db;
use Gobl\DBAL\DbConfig;
use Gobl\DBAL\Filters\Filters;
use Gobl\DBAL\Filters\FiltersTableScope;
use Gobl\DBAL\Interfaces\RDBMSInterface;
use Gobl\DBAL\Queries\QBSelect;
use OZONE\Core\CRUD\AccessReader;
use OZONE\Core\CRUD\RowScope;
use OZONE\Core\Exceptions\RuntimeException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class RowScopeTest.
 *
 * Each scope is compiled and run on a real database (SQLite in memory): what is asserted is the
 * rows a reader gets, through every link type a `via` follows.
 *
 * @internal
 */
#[CoversClass(RowScope::class)]
#[CoversClass(AccessReader::class)]
final class RowScopeTest extends TestCase
{
	private static ?RDBMSInterface $db = null;

	public function testReaderWordsAreReplaced(): void
	{
		$alice = new AccessReader('1', 'user', ['editor']);

		self::assertSame([1, 3], self::ids('posts', ['author_id', 'eq', AccessReader::ID], $alice));
		// The roles word is spread into the list it stands in.
		self::assertSame([2, 3], self::ids('posts', ['status', 'in', ['draft', AccessReader::ROLES]], new AccessReader('2', 'user', ['public'])));
	}

	public function testAnAnonymousReaderOpensNoRowOfItsOwn(): void
	{
		self::assertNull(RowScope::compile(self::table('posts'), ['author_id', 'eq', AccessReader::ID], new AccessReader(), self::db()));
		// No role to be among.
		self::assertNull(RowScope::compile(self::table('posts'), ['status', 'in', [AccessReader::ROLES]], new AccessReader('1'), self::db()));
	}

	public function testViaFollowsColumns(): void
	{
		// The posts whose author is named Bob.
		self::assertSame([2], self::ids('posts', ['via' => 'author', 'rows' => ['name', 'eq', 'Bob']]));
	}

	public function testViaFollowsAPivot(): void
	{
		// The posts carrying a tag the reader owns.
		self::assertSame([1, 2], self::ids(
			'posts',
			['via' => 'tags', 'rows' => ['owner_id', 'eq', AccessReader::ID]],
			new AccessReader('1')
		));
	}

	public function testViaFollowsAMorph(): void
	{
		self::assertSame([3], self::ids('posts', ['via' => 'notes', 'rows' => ['text', 'eq', 'pinned']]));
		// Without rows: any related row.
		self::assertSame([1, 3], self::ids('posts', ['via' => 'notes']));
	}

	public function testViaNestsAndCombines(): void
	{
		// Notes on a post whose author is the reader, or notes saying "loose".
		self::assertSame([1, 2, 3], self::ids('notes', [
			['via' => 'post', 'rows' => ['via' => 'author', 'rows' => ['id', 'eq', AccessReader::ID]]],
			'or',
			['text', 'eq', 'loose'],
		], new AccessReader('1')));
	}

	public function testAnUnknownRelationIsRefused(): void
	{
		$this->expectException(RuntimeException::class);

		RowScope::compile(self::table('posts'), ['via' => 'nope'], new AccessReader(), self::db());
	}

	public function testDepthIsBounded(): void
	{
		$rows = ['id', 'gt', 0];

		for ($i = 0; $i <= RowScope::MAX_DEPTH + 1; ++$i) {
			$rows = ['via' => 'author', 'rows' => ['via' => 'posts', 'rows' => $rows]];
		}

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('levels deep');

		RowScope::compile(self::table('posts'), $rows, new AccessReader(), self::db());
	}

	/**
	 * @return list<int>
	 */
	private static function ids(string $table_name, array $rows, ?AccessReader $reader = null): array
	{
		$table    = self::table($table_name);
		$compiled = RowScope::compile($table, $rows, $reader ?? new AccessReader(), self::db());

		self::assertNotNull($compiled);

		$qb = new QBSelect(self::db());

		$qb->from($table)
			->select($table, ['id']);
		$qb->andWhere(Filters::fromArray($compiled, $qb, new FiltersTableScope($table, $qb->getMainAlias($table))));

		$ids = \array_map('intval', $qb->execute()->fetchAll(\PDO::FETCH_COLUMN));

		\sort($ids);

		return $ids;
	}

	private static function table(string $name): \Gobl\DBAL\Table
	{
		return self::db()->getTableOrFail($name);
	}

	private static function db(): RDBMSInterface
	{
		if (null !== self::$db) {
			return self::$db;
		}

		$db = Db::newInstanceOf('sqlite', new DbConfig([
			'db_table_prefix' => 'rs',
			'db_host'         => ':memory:',
			'db_charset'      => 'utf8',
			'db_collate'      => 'utf8',
		]));
		$ns = $db->ns('RowScopeTest');

		$users = $ns->table('users', static function (TableBuilder $t): void {
			$t->id();
			$t->string('name');
		});
		$ns->table('tags', static function (TableBuilder $t): void {
			$t->id();
			$t->string('label');
			$t->foreign('owner_id', 'users', 'id');
		});
		$posts = $ns->table('posts', static function (TableBuilder $t): void {
			$t->id();
			$t->string('status');
			$t->foreign('author_id', 'users', 'id');
			// A morph parent is soft deletable.
			$t->softDeletable();

			$t->belongsTo('author')
				->from('users')
				->usingColumns(['author_id' => 'id']);
		});
		$ns->table('post_tags', static function (TableBuilder $t): void {
			$t->id();
			$t->foreign('post_id', 'posts', 'id');
			$t->foreign('tag_id', 'tags', 'id');
		});
		$ns->table('notes', static function (TableBuilder $t): void {
			$t->id();
			$t->string('text');
			$t->morph('noteable', null, null, true);
			$t->foreign('post_id', 'posts', 'id', true);

			$t->belongsTo('post')
				->from('posts')
				->usingColumns(['post_id' => 'id']);
		});

		$posts->factory(static function (TableBuilder $t): void {
			$t->hasMany('tags')
				->from('tags')
				->through('post_tags');
			$t->hasMany('notes')
				->from('notes')
				->usingMorph('noteable');
		});
		$users->factory(static function (TableBuilder $t): void {
			$t->hasMany('posts')
				->from('posts')
				->usingColumns(['id' => 'author_id']);
		});

		$db->lock();
		$db->executeMulti($db->getGenerator()->buildDatabase());

		$u  = $db->getTableOrFail('users')->getFullName();
		$t  = $db->getTableOrFail('tags')->getFullName();
		$p  = $db->getTableOrFail('posts')->getFullName();
		$pt = $db->getTableOrFail('post_tags')->getFullName();
		$n  = $db->getTableOrFail('notes')->getFullName();
		$pm = $db->getTableOrFail('posts')->getMorphType();

		$c = static fn (string $table, string $column): string => $db->getTableOrFail($table)->getColumnOrFail($column)->getFullName();

		$db->executeMulti(\implode("\n", [
			\sprintf("INSERT INTO %s (%s, %s) VALUES (1, 'Alice'), (2, 'Bob');", $u, $c('users', 'id'), $c('users', 'name')),
			\sprintf("INSERT INTO %s (%s, %s, %s) VALUES (1, 'a', 1), (2, 'b', 2);", $t, $c('tags', 'id'), $c('tags', 'label'), $c('tags', 'owner_id')),
			\sprintf(
				"INSERT INTO %s (%s, %s, %s) VALUES (1, 'editor', 1), (2, 'public', 2), (3, 'draft', 1);",
				$p,
				$c('posts', 'id'),
				$c('posts', 'status'),
				$c('posts', 'author_id')
			),
			\sprintf(
				'INSERT INTO %s (%s, %s, %s) VALUES (1, 1, 1), (2, 2, 1), (3, 3, 2);',
				$pt,
				$c('post_tags', 'id'),
				$c('post_tags', 'post_id'),
				$c('post_tags', 'tag_id')
			),
			\sprintf(
				"INSERT INTO %s (%s, %s, %s, %s, %s) VALUES (1, 'plain', 1, '%s', 1), (2, 'pinned', 3, '%s', 3), (3, 'loose', null, null, 2);",
				$n,
				$c('notes', 'id'),
				$c('notes', 'text'),
				$c('notes', 'noteable_id'),
				$c('notes', 'noteable_type'),
				$c('notes', 'post_id'),
				$pm,
				$pm
			),
		]));

		return self::$db = $db;
	}
}
