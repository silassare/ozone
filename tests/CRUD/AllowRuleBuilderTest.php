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

use Gobl\CRUD\Events\BeforeCreate;
use LogicException;
use Override;
use OZONE\Core\App\Context;
use OZONE\Core\CRUD\AccessReader;
use OZONE\Core\CRUD\AllowRuleBuilder;
use OZONE\Core\Http\HTTPEnvironment;
use OZONE\Core\OZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Class AllowRuleBuilderTest.
 *
 * Who a grant is for, read for an anonymous request: what a signed-in one is asked is tested over
 * HTTP, where a user really signs in.
 *
 * The suite's own root context is saved and restored around each case, as in RequestIsolationTest.
 *
 * @internal
 */
#[CoversClass(AllowRuleBuilder::class)]
final class AllowRuleBuilderTest extends TestCase
{
	/** @var array<string, null|Context> */
	private array $saved = [];

	private Context $context;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		foreach (['root_context', 'current_context'] as $name) {
			$this->saved[$name] = new ReflectionClass(Context::class)->getProperty($name)->getValue();
		}

		OZone::endRequest();

		$this->context = new Context(HTTPEnvironment::mock(['REQUEST_METHOD' => 'GET']));
	}

	#[Override]
	protected function tearDown(): void
	{
		foreach ($this->saved as $name => $value) {
			new ReflectionClass(Context::class)->getProperty($name)->setValue(null, $value);
		}

		parent::tearDown();
	}

	public function testAGrantForAnyoneAllowsAnAnonymousReader(): void
	{
		self::assertTrue($this->allows(new AllowRuleBuilder()->anyone()));
	}

	public function testAGrantWithNoConditionThrows(): void
	{
		$this->expectException(LogicException::class);

		$this->allows(new AllowRuleBuilder()->rows(['id', 'gt', 0]));
	}

	public function testSignedInIsAskedBothWays(): void
	{
		self::assertFalse($this->allows(new AllowRuleBuilder()->signedIn()));
		self::assertTrue($this->allows(new AllowRuleBuilder()->signedIn(false)));
	}

	public function testEveryConditionSetMustHold(): void
	{
		// Anonymous passes the first, and nobody anonymous has a type, roles or rights.
		self::assertFalse($this->allows(new AllowRuleBuilder()->anyone()->types(['admin'])));
		self::assertFalse($this->allows(new AllowRuleBuilder()->anyone()->roles(['editor'])));
		self::assertFalse($this->allows(new AllowRuleBuilder()->anyone()->rights(['posts.read'])));

		$unmet = new AllowRuleBuilder()->signedIn(false);

		$unmet->when(static fn (): bool => false);

		self::assertFalse($this->allows($unmet));
	}

	public function testWhatAGrantOpensIsKept(): void
	{
		$grant = new AllowRuleBuilder()
			->anyone()
			->rows(['owner_id', 'eq', AccessReader::ID])
			->set(['owner_id' => AccessReader::ID])
			->deny(['status'])
			->check(['category_id']);

		self::assertSame(['owner_id', 'eq', AccessReader::ID], $grant->getRows());
		self::assertSame(['owner_id' => AccessReader::ID], $grant->getSet());
		self::assertSame(['status'], $grant->getDeny());
		self::assertSame(['category_id'], $grant->getCheck());
		self::assertNull(new AllowRuleBuilder()->getRows());
	}

	public function testAnAnonymousReaderHasNoValues(): void
	{
		$reader = AccessReader::of($this->context);

		self::assertFalse($reader->isSomebody());
		self::assertNull($reader->valueOf(AccessReader::ID));
		self::assertSame([], $reader->valueOf(AccessReader::ROLES));
	}

	private function allows(AllowRuleBuilder $grant): bool
	{
		return $grant->allowed($this->context, new BeforeCreate(db()->getTableOrFail('oz_countries'), []))->isAllowed();
	}
}
