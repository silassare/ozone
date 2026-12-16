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

use LogicException;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Forms\AsyncValue;
use OZONE\Core\Forms\Rule;
use OZONE\Core\Forms\RuleSet;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Class RuleSetOverDataTest.
 *
 * A rule set read back from its array form and evaluated over plain data, with no form: the same
 * operators as a form's, a field ref a path into the data, and a refusal for what only a form can
 * give.
 *
 * @internal
 */
#[CoversClass(RuleSet::class)]
#[CoversClass(Rule::class)]
final class RuleSetOverDataTest extends TestCase
{
	public function testItIsReadBackFromItsArrayForm(): void
	{
		$set = new RuleSet()
			->eq('status', 'paid', 'Not paid.')
			->in('country', ['BJ', 'TG'])
			->or(static function (RuleSet $any): void {
				$any->gte('order.total', 100)->isNotNull('coupon');
			});

		$read = RuleSet::fromArray($set->toArray());

		self::assertSame($set->toArray(), $read->toArray());
	}

	public function testItIsEvaluatedOverPlainData(): void
	{
		$set = RuleSet::fromArray([
			'condition' => 'and',
			'rules'     => [
				['field_ref' => 'status', 'rule' => 'eq', 'value' => 'paid'],
				['field_ref' => 'country', 'rule' => 'in', 'value' => ['BJ', 'TG']],
				[
					'condition' => 'or',
					'rules'     => [
						['field_ref' => 'order.total', 'rule' => 'gte', 'value' => 100],
						['field_ref' => 'coupon', 'rule' => 'is_not_null'],
					],
				],
			],
		]);

		self::assertTrue($set->matches(['status' => 'paid', 'country' => 'BJ', 'order' => ['total' => 150.0]]));
		self::assertTrue($set->matches(['status' => 'paid', 'country' => 'TG', 'order' => ['total' => 10], 'coupon' => 'X']));
		self::assertFalse($set->matches(['status' => 'paid', 'country' => 'TG', 'order' => ['total' => 10]]));
		self::assertNotNull($set->getViolation());
		self::assertFalse($set->matches(['status' => 'open', 'country' => 'BJ', 'order' => ['total' => 150]]));
		self::assertSame('status', self::failedRule($set)->field_ref);
	}

	/**
	 * One set of operators: what a form's check compares, plain data compares the same way.
	 */
	public function testTheOperatorsAreAForms(): void
	{
		self::assertTrue(new RuleSet()->eq('price', 3)->matches(['price' => 3.0]), 'numbers by value');
		self::assertFalse(new RuleSet()->eq('price', 3)->matches(['price' => '3']), 'a number is no string');
		self::assertTrue(new RuleSet()->in('n', [1, 2])->matches(['n' => 2.0]));
		self::assertTrue(new RuleSet()->notIn('n', [1, 2])->matches(['n' => 3]));
		self::assertTrue(new RuleSet()->isNull('missing')->matches([]));
		self::assertTrue(new RuleSet()->lt('a', 2)->neq('a', 0)->lte('a', 1)->gt('a', 0)->matches(['a' => 1]));
		self::assertTrue(
			RuleSet::fromArray(['rules' => [['field_ref' => 'from', 'rule' => 'lt', 'target_ref' => 'to']]])
				->matches(['from' => 1, 'to' => 2]),
			'one field against another'
		);
	}

	public function testAValueComputedFromAFormIsRefusedOverData(): void
	{
		$set = new RuleSet()->eq('owner', AsyncValue::secret(static fn (): string => 'me'));

		$this->expectException(LogicException::class);

		$set->matches(['owner' => 'me']);
	}

	/**
	 * @param array<array-key, mixed> $data
	 */
	#[DataProvider('provideWhatIsNotARuleSetIsRefusedCases')]
	public function testWhatIsNotARuleSetIsRefused(array $data, string $why): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage($why);

		RuleSet::fromArray($data);
	}

	/**
	 * @return iterable<string, array{array<array-key, mixed>, string}>
	 */
	public static function provideWhatIsNotARuleSetIsRefusedCases(): iterable
	{
		yield 'withheld' => [['ref' => 'f', '$secret' => true], 'withheld'];

		yield 'computed value' => [['rules' => [['field_ref' => 'a', 'rule' => 'eq', 'value' => ['$preview' => null]]]], 'computed from a form'];

		yield 'unknown operator' => [['rules' => [['field_ref' => 'a', 'rule' => 'like', 'value' => 'x']]], '"rule" is one of'];

		yield 'in without a list' => [['rules' => [['field_ref' => 'a', 'rule' => 'in', 'value' => 'x']]], 'takes a list'];

		yield 'eq with a list' => [['rules' => [['field_ref' => 'a', 'rule' => 'eq', 'value' => ['x']]]], 'takes a scalar'];

		yield 'no field' => [['rules' => [['rule' => 'eq', 'value' => 'x']]], 'names its field'];

		yield 'unknown condition' => [['condition' => 'xor', 'rules' => []], 'not a rule set'];

		$deep = ['rules' => []];

		for ($i = 0; $i <= RuleSet::FROM_ARRAY_DEPTH_MAX; ++$i) {
			$deep = ['rules' => [$deep]];
		}

		yield 'nested too deep' => [$deep, 'nested deeper'];
	}

	private static function failedRule(RuleSet $set): Rule
	{
		$node = $set->getViolation()?->getNode();

		self::assertInstanceOf(Rule::class, $node);

		return $node;
	}
}
