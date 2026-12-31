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

namespace OZONE\Core\Forms;

use Gobl\DBAL\Types\Exceptions\TypesInvalidValueException;
use JsonException;
use Override;
use OZONE\Core\App\Settings;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Forms\Enums\SubFormKind;
use OZONE\Core\Lang\I18n;
use OZONE\Core\Lang\I18nMessage;
use PHPUtils\Interfaces\ArrayCapableInterface;
use PHPUtils\Traits\ArrayCapableTrait;

/**
 * Class SubForm.
 *
 * The type of a field whose value has a form of its own inside: one object (a group), a list of
 * objects (a repeat) or a map (a record). Its fields, rules and conditions are written on its own
 * refs (`email`, not `guests.email`) and checked for each item apart, so a sub-form may hold
 * whatever a form holds, other sub-forms included.
 *
 * What an item refuses is named by its path from the field: `guests.2.email`, `prices.eur`,
 * `prices.eur.@key` for the key itself, `guests.2.@ensure[0]` for a rule of the item.
 *
 * An item's rules read the item. What surrounds it is read by a {@see Field::validator()}, through
 * {@see FormValidationContext::getParent()}; a rule over the whole list belongs to the parent form.
 *
 * Declared with the helpers `group()`, `repeat()` and `record()` of a form or a fieldset.
 */
final class SubForm implements ArrayCapableInterface
{
	use ArrayCapableTrait;

	/** The two fields of a record's entry. */
	private const string KEY   = 'key';
	private const string VALUE = 'value';

	private Form $form;

	private int $min = 0;

	private ?int $max = null;

	private bool $sortable = false;

	private ?I18nMessage $item_label = null;

	/**
	 * SubForm constructor.
	 *
	 * @param SubFormKind         $kind  what the field holds
	 * @param int                 $depth how many forms are around this one
	 * @param callable(Form):void $build declares the fields of the form inside
	 *
	 * @throws RuntimeException when it is nested deeper than `OZ_FORM_MAX_DEPTH`, or when the entry of
	 *                          a record is not a key and a value
	 *
	 * @internal
	 */
	public function __construct(public readonly SubFormKind $kind, int $depth, callable $build)
	{
		$most = (int) Settings::get('oz.forms', 'OZ_FORM_MAX_DEPTH');

		// Checked before the fields are declared: a declaration that holds itself never ends.
		if ($depth > $most) {
			throw new RuntimeException(\sprintf(
				'A sub-form is nested deeper than %d levels ("OZ_FORM_MAX_DEPTH" of "oz.forms").',
				$most
			));
		}

		$this->form = new Form()->nestedAt($depth);

		if (SubFormKind::RECORD === $kind) {
			// First, so a condition on the value can read the key.
			$this->form->field(self::KEY)->required();
		}

		$build($this->form);

		if (SubFormKind::RECORD === $kind) {
			$fields = \array_keys($this->form->getFields());

			if ([self::KEY, self::VALUE] !== $fields || [] !== $this->form->getFieldsets()) {
				throw new RuntimeException('The entry of a record has two fields, "key" and "value".');
			}
		}
	}

	/**
	 * Deep-copies the form inside.
	 */
	public function __clone()
	{
		$this->form = new Form()->nestedAt($this->form->depth())->merge($this->form);
	}

	/**
	 * The fewest items accepted, 0 by default.
	 *
	 * @return $this
	 */
	public function min(int $min): static
	{
		$this->assertCounted('minimum');

		if ($min < 0 || (null !== $this->max && $min > $this->max)) {
			throw new RuntimeException(\sprintf('At least %d items cannot be asked for.', $min));
		}

		$this->min = $min;

		return $this;
	}

	/**
	 * The most items accepted, `OZ_FORM_ITEMS_MAX` by default, which it may pass.
	 *
	 * @return $this
	 */
	public function max(int $max): static
	{
		$this->assertCounted('maximum');

		if ($max < 0 || $max < $this->min) {
			throw new RuntimeException(\sprintf('At most %d items cannot be asked for.', $max));
		}

		$this->max = $max;

		return $this;
	}

	/**
	 * Says a person may reorder the items. A client's business: the order sent is the order kept.
	 *
	 * @return $this
	 */
	public function sortable(bool $sortable = true): static
	{
		$this->assertRepeated('sorted');

		$this->sortable = $sortable;

		return $this;
	}

	/**
	 * What names an item to a person, filled by the client with the item's own values: `{name}`.
	 *
	 * @return $this
	 */
	public function itemLabel(I18nMessage|string|null $label): static
	{
		$this->assertRepeated('labelled');

		$this->item_label = \is_string($label) ? I18n::m($label) : $label;

		return $this;
	}

	/**
	 * The form inside: a group's, an item's, or a record's entry (`key` and `value`).
	 */
	public function getForm(): Form
	{
		return $this->form;
	}

	/**
	 * The fewest items accepted.
	 */
	public function getMin(): int
	{
		return $this->min;
	}

	/**
	 * The most items accepted: the one declared, else the project's.
	 */
	public function getMax(): int
	{
		return $this->max ?? \max($this->min, (int) Settings::get('oz.forms', 'OZ_FORM_ITEMS_MAX'));
	}

	/**
	 * Checks a value and gives it back clean, each item by the form inside.
	 *
	 * @param bool $stored whether the value was cleaned by an earlier request, and is checked again
	 *                     against the form as it is now
	 *
	 * @throws InvalidFormException       when an item refuses, its path in the data
	 * @throws TypesInvalidValueException when the value as a whole is refused
	 *
	 * @internal used by {@see Field}
	 */
	public function clean(mixed $value, FormValidationContext $ctx, bool $stored = false): array
	{
		$items = $this->open($value, $ctx, $stored);

		if (\count($items) < $this->min) {
			throw new TypesInvalidValueException('OZ_FIELD_TOO_FEW_ITEMS', ['min' => $this->min]);
		}

		$keys = [];

		foreach ($items as $key => $item) {
			try {
				$this->form->validateIn($item);

				if (SubFormKind::RECORD === $this->kind) {
					$this->assertKey($item->getCleanFormData()->get(self::KEY), $keys);
				}
			} catch (InvalidFormException $e) {
				$data = $e->getData(true);

				foreach (['field', 'rule'] as $name) {
					if (\is_string($data[$name] ?? null)) {
						$e->mergeData([$name => $this->at($key, $data[$name])]);
					}
				}

				throw $e;
			}
		}

		return $this->close($items);
	}

	/**
	 * Opens a value: one context per item, by the key it was sent under (`0` for a group's only one).
	 *
	 * @return array<array-key, FormValidationContext>
	 *
	 * @throws InvalidFormException       when an item is not an object
	 * @throws TypesInvalidValueException when it is not what the kind holds, or holds too many items
	 *
	 * @internal
	 */
	public function open(mixed $value, FormValidationContext $ctx, bool $stored = false): array
	{
		// A multipart body has no way to write an empty list, nor a client one to say a tree apart
		// from its leaves: JSON in the one part is accepted, as a list or a map accepts it.
		if (\is_string($value)) {
			try {
				$value = \json_decode($value, true, 512, \JSON_THROW_ON_ERROR);
			} catch (JsonException) {
				$value = null;
			}
		}

		$fits = \is_array($value) && match ($this->kind) {
			SubFormKind::GROUP => [] === $value || !\array_is_list($value),
			// The keys may have gaps: a client that removed an item sends the others as they were.
			SubFormKind::REPEAT => \array_all($value, static fn (mixed $_, int|string $key) => \is_int($key)),
			SubFormKind::RECORD => true,
		};

		if (!$fits) {
			throw new TypesInvalidValueException(
				SubFormKind::REPEAT === $this->kind ? 'OZ_FIELD_SHOULD_BE_A_LIST' : 'OZ_FIELD_SHOULD_BE_A_GROUP',
				['_value' => $value]
			);
		}

		if (SubFormKind::GROUP === $this->kind) {
			return [$ctx->child($this->form, $value, $stored)];
		}

		$max = $this->getMax();

		// Before any item is opened: the count is what bounds the work.
		if (\count($value) > $max) {
			throw new TypesInvalidValueException('OZ_FIELD_TOO_MANY_ITEMS', ['max' => $max]);
		}

		$items = [];

		foreach ($value as $key => $item) {
			if (SubFormKind::RECORD === $this->kind) {
				$item = [self::KEY => (string) $key, self::VALUE => $item];
			} elseif (!\is_array($item)) {
				throw new InvalidFormException('OZ_FIELD_SHOULD_BE_A_GROUP', [
					'field'  => (string) $key,
					'_value' => $item,
				]);
			}

			$items[$key] = $ctx->child(
				$this->form,
				$item,
				$stored,
				SubFormKind::REPEAT === $this->kind ? \count($items) : null
			);
		}

		return $items;
	}

	/**
	 * What opened items hold once clean: the object, the list, or the map.
	 *
	 * @param array<array-key, FormValidationContext> $items
	 *
	 * @internal
	 */
	public function close(array $items): array
	{
		$out = [];

		foreach ($items as $item) {
			$clean = $item->getCleanFormData();

			if (SubFormKind::GROUP === $this->kind) {
				return $clean->toArray();
			}

			if (SubFormKind::REPEAT === $this->kind) {
				$out[] = $clean->toArray();

				continue;
			}

			$key = $clean->get(self::KEY);

			if (\is_int($key) || \is_string($key)) {
				$out[$key] = $clean->get(self::VALUE);
			}
		}

		return $out;
	}

	/**
	 * The path, from the field, of a ref of the form inside for the item under that key.
	 *
	 * @internal
	 */
	public function at(int|string $key, string $ref): string
	{
		if (SubFormKind::GROUP === $this->kind) {
			return $ref;
		}

		if (SubFormKind::RECORD === $this->kind) {
			// The value is what the entry is: `value.city` is `<key>.city`, `value@if` is `<key>@if`.
			if (1 === \preg_match('~^value(?=$|[.@])~', $ref)) {
				return $key . \substr($ref, \strlen(self::VALUE));
			}

			if (1 === \preg_match('~^key(?=$|@)~', $ref)) {
				return $key . '.@' . $ref;
			}
		}

		return $key . '.' . $ref;
	}

	/**
	 * The form inside is sent as a form is: its fields, its fieldsets and its rules, on its own refs.
	 *
	 * @return array{
	 *  type: 'group'|'record'|'repeat',
	 *  form: array{
	 *   fields: array<string, Field>,
	 *   fieldsets: array<string, Fieldset>,
	 *   expect: list<RuleSet>,
	 *   ensure: list<RuleSet>
	 *  },
	 *  min?: int,
	 *  max?: int,
	 *  max_declared?: bool,
	 *  sortable?: bool,
	 *  item_label?: null|I18nMessage
	 * }
	 */
	#[Override]
	public function toArray(): array
	{
		$out = [
			'type' => $this->kind->value,
			'form' => [
				'fields'    => $this->form->getFields(),
				'fieldsets' => $this->form->getFieldsets(),
				'expect'    => $this->form->getPreValidationRules(),
				'ensure'    => $this->form->getPostValidationRules(),
			],
		];

		if (SubFormKind::GROUP !== $this->kind) {
			$out['min']          = $this->min;
			$out['max']          = $this->getMax();
			$out['max_declared'] = null !== $this->max;
		}

		if (SubFormKind::REPEAT === $this->kind) {
			$out['sortable']   = $this->sortable;
			$out['item_label'] = $this->item_label;
		}

		return $out;
	}

	/**
	 * Refuses a key that cannot be one, or that another entry's cleaned to already.
	 *
	 * @param array<array-key, true> $keys the keys met so far
	 *
	 * @throws InvalidFormException
	 */
	private function assertKey(mixed $key, array &$keys): void
	{
		if (!\is_int($key) && !\is_string($key)) {
			throw new InvalidFormException('OZ_FIELD_KEY_INVALID', ['field' => self::KEY]);
		}

		if (isset($keys[$key])) {
			throw new InvalidFormException('OZ_FIELD_KEY_DUPLICATED', ['field' => self::KEY]);
		}

		$keys[$key] = true;
	}

	private function assertCounted(string $what): void
	{
		if (SubFormKind::GROUP === $this->kind) {
			throw new RuntimeException(\sprintf('A group is one object: it has no %s of items.', $what));
		}
	}

	private function assertRepeated(string $what): void
	{
		if (SubFormKind::REPEAT !== $this->kind) {
			throw new RuntimeException(\sprintf('Only the items of a repeat are %s.', $what));
		}
	}
}
