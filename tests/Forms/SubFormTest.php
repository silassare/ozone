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

use Gobl\DBAL\Types\TypeInt;
use Gobl\DBAL\Types\TypeString;
use OpenApi\Annotations\OpenApi;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Forms\AsyncValue;
use OZONE\Core\Forms\Fieldset;
use OZONE\Core\Forms\Form;
use OZONE\Core\Forms\FormData;
use OZONE\Core\Forms\FormDataClean;
use OZONE\Core\Forms\FormValidationContext;
use OZONE\Core\Forms\Resume\FormSessionManager;
use OZONE\Core\Forms\SubForm;
use OZONE\Core\REST\ApiDoc\GoblSchemaMapper;
use OZONE\Core\REST\ApiDoc\ResponseBuilder;
use OZONE\Core\REST\ApiDoc\SchemaBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Class SubFormTest.
 *
 * @internal
 */
#[CoversClass(SubForm::class)]
final class SubFormTest extends TestCase
{
	public function testAGroupIsOneValueLeftOutWholeUnlessRequired(): void
	{
		$form = new Form();
		$form->group('address', static function (Form $address): void {
			$address->string('street', true);
			$address->int('number');
		});

		self::assertSame(
			['address' => ['street' => 'Rue 12', 'number' => 4]],
			self::clean($form, ['address' => ['street' => 'Rue 12', 'number' => '4', 'other' => 'x']])
		);
		self::assertSame([], self::clean($form, []));
		self::assertSame(['address' => null], self::clean($form, ['address' => null]));
		self::assertSame(
			['OZ_FORM_MISSING_REQUIRED_FIELD', 'address.street'],
			self::refusal($form, ['address' => []])
		);
		self::assertSame(['OZ_FIELD_SHOULD_BE_A_GROUP', 'address'], self::refusal($form, ['address' => ['Rue 12']]));

		$form->getField('address')?->required();

		self::assertSame(['OZ_FORM_MISSING_REQUIRED_FIELD', 'address'], self::refusal($form, []));
		self::assertSame(['OZ_FORM_MISSING_REQUIRED_FIELD', 'address'], self::refusal($form, ['address' => null]));
	}

	public function testARepeatIsAListWhoseRefusalsNameTheItemAsItWasSent(): void
	{
		$form = self::guests();

		// The gap an item removed left in a multipart body: the list has none, a refusal names the key sent.
		self::assertSame(
			['guests' => [['name' => 'Ada', 'age' => 36], ['name' => 'Bob', 'age' => 7]]],
			self::clean($form, ['guests' => [0 => ['name' => 'Ada', 'age' => 36], 2 => ['name' => 'Bob', 'age' => 7]]])
		);
		self::assertSame(
			['OZ_FORM_MISSING_REQUIRED_FIELD', 'guests.2.name'],
			self::refusal($form, ['guests' => [0 => ['name' => 'Ada'], 2 => ['age' => 7]]])
		);
		self::assertSame(
			['OZ_FIELD_SHOULD_BE_A_GROUP', 'guests.1'],
			self::refusal($form, ['guests' => [['name' => 'Ada'], 'Bob']])
		);
		self::assertSame(['guests' => []], self::clean($form, ['guests' => '[]']));
	}

	public function testItsBoundsAreDeclaredElseTheProjects(): void
	{
		$form = self::guests();
		$list = $form->getField('guests')?->getType();

		self::assertInstanceOf(SubForm::class, $list);
		self::assertSame(100, $list->getMax());
		self::assertSame(
			['OZ_FIELD_TOO_MANY_ITEMS', 'guests'],
			self::refusal($form, ['guests' => \array_fill(0, 101, ['name' => 'Ada'])])
		);

		// A declared one may pass the project's.
		$list->min(1)->max(101);

		self::assertCount(101, self::clean($form, ['guests' => \array_fill(0, 101, ['name' => 'Ada'])])['guests']);
		self::assertSame(['OZ_FIELD_TOO_FEW_ITEMS', 'guests'], self::refusal($form, ['guests' => []]));
	}

	public function testAnItemsConditionsAndRulesReadTheItem(): void
	{
		$form = new Form('trip');
		$form->repeat('legs', static function (Form $leg): void {
			$leg->int('start', true);
			$leg->int('end', true);
			$leg->string('note', true)->if()->gt('end', 10);
			$leg->ensure()->gte('end', $leg->field('start'));
		});

		self::assertSame(
			['trip' => ['legs' => [['start' => 1, 'end' => 2], ['start' => 3, 'end' => 12, 'note' => 'long']]]],
			self::clean($form, ['trip' => ['legs' => [
				['start' => 1, 'end' => 2, 'note' => 'not asked'],
				['start' => 3, 'end' => 12, 'note' => 'long'],
			]]])
		);
		self::assertSame(
			['OZ_FORM_MISSING_REQUIRED_FIELD', 'trip.legs.1.note'],
			self::refusal($form, ['trip' => ['legs' => [['start' => 1, 'end' => 2], ['start' => 3, 'end' => 12]]]])
		);

		try {
			self::clean($form, ['trip' => ['legs' => [['start' => 1, 'end' => 2], ['start' => 3, 'end' => 2]]]]);
			self::fail('The rule of the item did not hold.');
		} catch (InvalidFormException $e) {
			self::assertSame('trip.legs.1.@ensure[0]', $e->getData()['rule']);
		}
	}

	public function testARecordChecksEachKeyAndItsValue(): void
	{
		$form = new Form();
		$form->record('prices', static function (Form $entry): void {
			$entry->string('key')->configureType(static fn (TypeString $t) => $t->pattern('~^[a-z]{3}$~'));
			$entry->group('value', static function (Form $price): void {
				$price->int('amount', true);
			});
		});

		self::assertSame(
			['prices' => ['eur' => ['amount' => 5], 'xof' => ['amount' => 3000]]],
			self::clean($form, ['prices' => ['eur' => ['amount' => '5'], 'xof' => ['amount' => 3000]]])
		);
		self::assertSame(
			'prices.eur.amount',
			self::refusal($form, ['prices' => ['eur' => ['amount' => 'five']]])[1]
		);
		self::assertSame('prices.EURO.@key', self::refusal($form, ['prices' => ['EURO' => ['amount' => 5]]])[1]);
	}

	public function testTwoKeysThatCleanToOneAreRefused(): void
	{
		$form = new Form();
		$form->record('tints', static function (Form $entry): void {
			$entry->color('key');
			$entry->string('value');
		});

		self::assertSame(
			['OZ_FIELD_KEY_DUPLICATED', 'tints.#FF6F00.@key'],
			self::refusal($form, ['tints' => ['#ff6f00' => 'a', '#FF6F00' => 'b']])
		);
	}

	public function testTheEntryOfARecordIsAKeyAndAValue(): void
	{
		$this->expectException(RuntimeException::class);

		new Form()->record('prices', static function (Form $entry): void {
			$entry->int('value');
			$entry->int('other');
		});
	}

	public function testAFieldsetHoldsOneAndAnItemHoldsAFieldset(): void
	{
		$form = new Form();
		$form->fieldset('trip', static function (Fieldset $trip): void {
			$trip->repeat('guests', static function (Form $guest): void {
				$guest->string('name', true);
				$guest->fieldset('contact', static function (Fieldset $contact): void {
					$contact->int('phone', true);
				})->if()->eq('name', 'Ada');
			});
		});

		$sent = ['trip' => ['guests' => [['name' => 'Bob'], ['name' => 'Ada', 'contact' => ['phone' => 12]]]]];

		self::assertSame($sent, self::clean($form, $sent));
		self::assertSame(
			['OZ_FORM_MISSING_REQUIRED_FIELD', 'trip.guests.0.contact.phone'],
			self::refusal($form, ['trip' => ['guests' => [['name' => 'Ada']]]])
		);
	}

	public function testItNestsAsDeepAsTheProjectSaysAndNoDeeper(): void
	{
		$nest = static function (Form $form, int $left) use (&$nest): void {
			if ($left > 0) {
				$form->group('in', static fn (Form $in) => $nest($in, $left - 1));
			}
		};

		$nest(new Form(), 16);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OZ_FORM_MAX_DEPTH');

		$nest(new Form(), 17);
	}

	public function testAnItemsValidatorReadsWhatIsAround(): void
	{
		$form = new Form();
		$form->int('most');
		$form->repeat('lots', static function (Form $lot): void {
			$lot->int('count')->validator(static function (int $count, FormValidationContext $ctx): int {
				return \min($count, (int) $ctx->getParent()?->getCleanFormData()->get('most'));
			});
		});

		self::assertSame(
			['most' => 5, 'lots' => [['count' => 5], ['count' => 2]]],
			self::clean($form, ['most' => 5, 'lots' => [['count' => 9], ['count' => 2]]])
		);
	}

	public function testAnItemKnowsItsPlaceInItsList(): void
	{
		$place = static fn (mixed $_, FormValidationContext $ctx): int => $ctx->getIndex() ?? -1;
		$form  = new Form();
		$form->repeat('guests', static function (Form $guest) use ($place): void {
			$guest->int('place')->validator($place);
		});
		$form->group('host', static function (Form $host) use ($place): void {
			$host->int('place')->validator($place);
		});
		$form->record('seats', static function (Form $entry) use ($place): void {
			$entry->int('value')->validator($place);
		});

		// Its place in the list kept, not the key it was sent under; a group and a record have none.
		self::assertSame(
			['guests' => [['place' => 0], ['place' => 1]], 'host' => ['place' => -1], 'seats' => ['a' => -1]],
			self::clean($form, [
				'guests' => [0 => ['place' => 9], 4 => ['place' => 9]],
				'host'   => ['place' => 9],
				'seats'  => ['a' => 9],
			])
		);
	}

	public function testAStoredValueIsCheckedAgainWithoutItsValidators(): void
	{
		$form = new Form();
		$form->repeat('lots', static function (Form $lot): void {
			$lot->int('count', true)->validator(static fn (int $count): int => $count * 2);
			$lot->expect()->isNotNull('count');
		});

		$stored = new FormDataClean(['lots' => [['count' => 4, 'gone' => 1]]]);

		self::assertSame(['lots' => [['count' => 4]]], $form->validate(new FormData(), $stored)->toArray());

		// The form changed since: what it refuses now is dropped, to be sent again.
		$list = $form->getField('lots')?->getType();
		self::assertInstanceOf(SubForm::class, $list);
		$list->getForm()->getField('count')?->configureType(static fn (TypeInt $t) => $t->max(3));

		try {
			$form->validate(new FormData(), $stored);
			self::fail('The stored item was accepted.');
		} catch (InvalidFormException $e) {
			self::assertSame('lots.0.count', $e->getData()['field']);
			self::assertFalse($stored->has('lots'));
		}
	}

	public function testItIsSentAsAFormIsOnItsOwnRefs(): void
	{
		$form = self::guests();
		$form->getField('guests')?->configureType(
			static fn (SubForm $guests) => $guests->min(1)->max(5)->sortable()->itemLabel('{name}')
		);

		$sent = $form->toClientArray()['fields']['guests']['type'];

		self::assertSame(['repeat', 1, 5, true], [$sent['type'], $sent['min'], $sent['max'], $sent['sortable']]);
		self::assertSame(['name', 'age'], \array_keys($sent['form']['fields']));
		self::assertSame('name', $sent['form']['fields']['name']['ref']);
		self::assertNotNull($sent['item_label']);
		self::assertTrue($sent['max_declared']);

		// The project's limit is sent as the most, and said not to be the form's own.
		$sent = self::guests()->toClientArray()['fields']['guests']['type'];

		self::assertGreaterThan(0, $sent['max']);
		self::assertFalse($sent['max_declared']);
	}

	public function testARuleItsFieldDoesNotAllowIsReportedInside(): void
	{
		$form = new Form();
		$form->group('options', static function (Form $options): void {
			$options->bool('active');
			$options->int('count')->if()->gt('active', 1);
		});

		$this->expectException(RuntimeException::class);

		$form->toArray();
	}

	public function testAMergedFormKeepsItsOwnCopy(): void
	{
		$source = self::guests();
		$merged = new Form()->merge($source);
		$list   = $merged->getField('guests')?->getType();

		self::assertInstanceOf(SubForm::class, $list);
		$list->max(1)->getForm()->string('added', true);

		self::assertSame(
			['guests' => [['name' => 'Ada'], ['name' => 'Bob']]],
			self::clean($source, ['guests' => [['name' => 'Ada'], ['name' => 'Bob']]])
		);
	}

	public function testAListOfSubFormsIsARepeat(): void
	{
		$this->expectException(RuntimeException::class);

		self::guests()->getField('guests')?->multiple();
	}

	public function testASecretConditionInAnItemIsAnsweredByItsPath(): void
	{
		$secret = AsyncValue::secret(static fn () => 'Ada');
		$form   = new Form();
		$form->repeat('guests', static function (Form $guest) use ($secret): void {
			$guest->string('name');
			$guest->string('code', true)->if()->eq('name', $secret);
			$guest->ensure()->neq('name', $secret);
		});
		$form->record('notes', static function (Form $entry) use ($secret): void {
			$entry->string('value')->if()->eq('key', $secret);
		});

		$answer = new ReflectionMethod(FormSessionManager::class, 'evaluateForm')->invoke(
			null,
			$form,
			new FormValidationContext(
				new FormData(['guests' => [['name' => 'Bob'], ['name' => 'Ada']], 'notes' => ['Ada' => 'x']]),
				new FormDataClean()
			),
			static fn (string $ref): string => $ref
		);

		self::assertSame(
			['guests.0.code' => false, 'guests.1.code' => true, 'notes.Ada' => true],
			$answer['visibility']
		);
		self::assertSame(
			['guests.0.@ensure[0]' => true, 'guests.1.@ensure[0]' => false],
			\array_column($answer['ensure'], 'passes', 'ref')
		);
	}

	public function testItIsDocumentedAsWhatItHolds(): void
	{
		$form = self::guests();
		$form->record('prices', static function (Form $entry): void {
			$entry->int('value', true);
		});

		$schemas = new SchemaBuilder(new OpenApi([]));
		$body    = new ResponseBuilder($schemas, new GoblSchemaMapper($schemas))->requestBodyFromForm($form);
		$json    = \json_decode($body->toJson(), true)['content']['application/json']['schema']['properties'];

		self::assertSame(['array', 100], [$json['guests']['type'], $json['guests']['maxItems']]);
		self::assertSame(['name'], $json['guests']['items']['required']);
		self::assertSame('integer', $json['prices']['additionalProperties']['type']);
	}

	private static function guests(): Form
	{
		$form = new Form();
		$form->repeat('guests', static function (Form $guest): void {
			$guest->string('name', true);
			$guest->int('age');
		});

		return $form;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function clean(Form $form, array $data): array
	{
		return $form->validate(new FormData($data))->toArray();
	}

	/**
	 * What refused a value: its message, and the field named.
	 *
	 * @return array{string, mixed}
	 */
	private static function refusal(Form $form, array $data): array
	{
		try {
			self::clean($form, $data);
		} catch (InvalidFormException $e) {
			return [$e->getMessage(), $e->getData()['field'] ?? null];
		}

		self::fail('The values were accepted.');
	}
}
