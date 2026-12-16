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

namespace OZONE\Tests\Access;

use Gobl\DBAL\Table;
use Gobl\ORM\ORMEntity;
use Override;
use OZONE\Core\Access\Services\AccessRightsService;
use OZONE\Core\App\Context;
use OZONE\Core\CRUD\BaseHandler;
use OZONE\Core\Http\HTTPEnvironment;
use OZONE\Core\OZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Class AccessRightsForReaderTest.
 *
 * What `/access-rights/me` answers an anonymous reader: no rights, and the tables whose grants let
 * them do something, a private table never, one letting them do nothing never.
 *
 * The handlers are built without their listeners, so nothing of the suite's tables changes, and the
 * registry of handlers and the suite's contexts are restored around each case.
 *
 * @internal
 */
#[CoversClass(AccessRightsService::class)]
final class AccessRightsForReaderTest extends TestCase
{
	/** @var array<string, mixed> */
	private array $saved = [];

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		foreach (['root_context', 'current_context'] as $name) {
			$this->saved[$name] = new ReflectionClass(Context::class)->getProperty($name)->getValue();
		}

		$this->saved['handlers'] = new ReflectionClass(BaseHandler::class)->getProperty('handlers')->getValue();

		new ReflectionClass(BaseHandler::class)->getProperty('handlers')->setValue(null, []);
	}

	#[Override]
	protected function tearDown(): void
	{
		new ReflectionClass(BaseHandler::class)->getProperty('handlers')->setValue(null, $this->saved['handlers']);

		foreach (['root_context', 'current_context'] as $name) {
			new ReflectionClass(Context::class)->getProperty($name)->setValue(null, $this->saved[$name]);
		}

		parent::tearDown();
	}

	public function testAnAnonymousReaderIsToldWhatTheGrantsLetThemDo(): void
	{
		self::handler('oz_countries', static function (BaseHandler $h): void {
			$h->grant('read_all')->anyone();
			$h->grant('read')->signedIn(false);
			$h->grant('update')->signedIn();
		});
		self::handler('oz_usernames', static function (BaseHandler $h): void {
			$h->grant('read_all')->anyone();
		});
		self::handler('oz_files', static function (BaseHandler $h): void {
			$h->grant('read_all')->signedIn();
		});

		OZone::endRequest();

		$answer = AccessRightsService::forReader(new Context(HTTPEnvironment::mock(['REQUEST_METHOD' => 'GET'])));

		self::assertSame([], $answer['list']);
		self::assertSame(['oz_countries'], \array_keys($answer['tables']));

		$actions = $answer['tables']['oz_countries']['actions'];

		self::assertSame('all', $actions['get_all']);
		self::assertSame('all', $actions['get_one']);
		self::assertSame('none', $actions['update_one']);
		self::assertSame([], $answer['tables']['oz_countries']['writes']);
	}

	/**
	 * A handler of a table with the grants given, its listeners left out.
	 *
	 * @param callable(BaseHandler): void $grants
	 */
	private static function handler(string $table, callable $grants): void
	{
		new /** @extends BaseHandler<ORMEntity> */ class(db()->getTableOrFail($table), $grants) extends BaseHandler {
			public function __construct(Table $table, callable $grants)
			{
				$grants($this);

				parent::__construct($table);
			}

			#[Override]
			public static function register(): void {}

			#[Override]
			protected function listen(): void {}
		};
	}
}
