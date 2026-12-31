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

namespace OZONE\Core\Forms\Traits;

use BackedEnum;
use Gobl\DBAL\Types\Exceptions\TypesException;
use Gobl\DBAL\Types\Interfaces\TypeInterface;
use Gobl\DBAL\Types\TypeBigint;
use Gobl\DBAL\Types\TypeBool;
use Gobl\DBAL\Types\TypeDate;
use Gobl\DBAL\Types\TypeDecimal;
use Gobl\DBAL\Types\TypeEnum;
use Gobl\DBAL\Types\TypeFloat;
use Gobl\DBAL\Types\TypeInt;
use Gobl\DBAL\Types\TypeJson;
use Gobl\DBAL\Types\TypeList;
use Gobl\DBAL\Types\TypeMap;
use Gobl\DBAL\Types\TypeString;
use OZONE\Core\Columns\Types\TypeCC2;
use OZONE\Core\Columns\Types\TypeColor;
use OZONE\Core\Columns\Types\TypeDateRange;
use OZONE\Core\Columns\Types\TypeDuration;
use OZONE\Core\Columns\Types\TypeEmail;
use OZONE\Core\Columns\Types\TypeFile;
use OZONE\Core\Columns\Types\TypeGender;
use OZONE\Core\Columns\Types\TypePassword;
use OZONE\Core\Columns\Types\TypePhone;
use OZONE\Core\Columns\Types\TypeUrl;
use OZONE\Core\Columns\Types\TypeUsername;
use OZONE\Core\Forms\Enums\SubFormKind;
use OZONE\Core\Forms\Field;
use OZONE\Core\Forms\Fieldset;
use OZONE\Core\Forms\Form;
use OZONE\Core\Forms\SubForm;
use OZONE\Core\Forms\TypesSwitcher;

/**
 * Trait FieldContainerHelpersTrait.
 *
 * Every helper returns the {@see Field}, so field-level configuration chains
 * directly. Configure the type with {@see Field::configureType()}:
 *
 * ```php
 * $this->string('name', true)
 *     ->configureType(static fn (TypeString $t) => $t->min(2)->max(60))
 *     ->label('Full name');
 * ```
 */
trait FieldContainerHelpersTrait
{
	/**
	 * Creates a new field of type string.
	 */
	public function string(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeString(), $required);
	}

	/**
	 * Creates a new field of type bigint.
	 */
	public function bigint(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeBigint(), $required);
	}

	/**
	 * Creates a new field of type int.
	 */
	public function int(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeInt(), $required);
	}

	/**
	 * Creates a new field of type decimal.
	 */
	public function decimal(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeDecimal(), $required);
	}

	/**
	 * Creates a new field of type float.
	 */
	public function float(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeFloat(), $required);
	}

	/**
	 * Creates a new field of type enum.
	 *
	 * @param class-string<BackedEnum> $enum_class
	 *
	 * @throws TypesException
	 */
	public function enum(string $name, string $enum_class, bool $required = false): Field
	{
		return $this->withType($name, new TypeEnum($enum_class), $required);
	}

	/**
	 * Creates a new field of type bool.
	 */
	public function bool(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeBool(), $required);
	}

	/**
	 * Creates a new field of type date.
	 */
	public function date(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeDate(), $required);
	}

	/**
	 * Creates a new field of type date formatted as timestamp.
	 */
	public function timestamp(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeDate()->format('timestamp'), $required);
	}

	/**
	 * Creates a new field of type list.
	 */
	public function list(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeList(), $required);
	}

	/**
	 * Creates a new field of type map.
	 */
	public function map(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeMap(), $required);
	}

	/**
	 * Creates a new field of type json.
	 */
	public function json(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeJson(), $required);
	}

	/**
	 * Creates a new field of type switcher.
	 */
	public function switcher(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypesSwitcher(), $required);
	}

	/**
	 * Creates a new field of type cc2.
	 */
	public function cc2(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeCC2(), $required);
	}

	/**
	 * Creates a new field of type color.
	 */
	public function color(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeColor(), $required);
	}

	/**
	 * Creates a new field of type date range.
	 */
	public function dateRange(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeDateRange(), $required);
	}

	/**
	 * Creates a new field of type duration.
	 */
	public function duration(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeDuration(), $required);
	}

	/**
	 * Creates a new field of type email.
	 */
	public function email(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeEmail(), $required);
	}

	/**
	 * Creates a new field of type file.
	 */
	public function file(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeFile(), $required);
	}

	/**
	 * Creates a new field of type gender.
	 */
	public function gender(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeGender(), $required);
	}

	/**
	 * Creates a new field holding an object, checked by a form of its own.
	 *
	 * ```php
	 * $form->group('address', static function (Form $address): void {
	 *     $address->string('street', true);
	 *     $address->cc2('country', true);
	 * });
	 * ```
	 *
	 * A {@see Fieldset} is the form's own fields drawn together; a group is one value, which may be left
	 * out whole, nest, and be what an item or a record's value holds.
	 *
	 * @param callable(Form):void $build declares the group's fields, on refs of their own
	 */
	public function group(string $name, callable $build, bool $required = false): Field
	{
		return $this->withSubForm($name, SubFormKind::GROUP, $build, $required);
	}

	/**
	 * Creates a new field holding a list of objects, each checked by a form of its own.
	 *
	 * ```php
	 * $form->repeat('guests', static function (Form $guest): void {
	 *     $guest->string('name', true);
	 *     $guest->email('email');
	 * })->configureType(static fn (SubForm $guests) => $guests->min(1)->max(5)->itemLabel('GUEST_NAMED'));
	 * ```
	 *
	 * @param callable(Form):void $build declares an item's fields, on refs of their own
	 */
	public function repeat(string $name, callable $build, bool $required = false): Field
	{
		return $this->withSubForm($name, SubFormKind::REPEAT, $build, $required);
	}

	/**
	 * Creates a new field holding a map, each entry checked by a form of two fields: `key`, a string
	 * unless declared otherwise, and `value`, of any type, a sub-form included.
	 *
	 * ```php
	 * $form->record('prices', static function (Form $entry): void {
	 *     $entry->string('key')->configureType(static fn (TypeString $t) => $t->pattern('~^[a-z]{3}$~'));
	 *     $entry->decimal('value', true);
	 * });
	 * ```
	 *
	 * @param callable(Form):void $build declares the entry's `value`, and its `key` where it is not any text
	 */
	public function record(string $name, callable $build, bool $required = false): Field
	{
		return $this->withSubForm($name, SubFormKind::RECORD, $build, $required);
	}

	/**
	 * Creates a new field of type phone.
	 */
	public function phone(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypePhone(), $required);
	}

	/**
	 * Creates a new field of type password.
	 */
	public function password(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypePassword(), $required);
	}

	/**
	 * Creates a new field of type url.
	 */
	public function url(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeUrl(), $required);
	}

	/**
	 * Creates a new field of type user name.
	 */
	public function username(string $name, bool $required = false): Field
	{
		return $this->withType($name, new TypeUsername(), $required);
	}

	/**
	 * Helper method to create a field holding a sub-form, one level deeper than its container.
	 *
	 * @param callable(Form):void $build
	 */
	private function withSubForm(string $name, SubFormKind $kind, callable $build, bool $required): Field
	{
		return $this->withType($name, new SubForm($kind, $this->depth() + 1, $build), $required);
	}

	/**
	 * Helper method to create a field with a given type and required flag.
	 */
	private function withType(
		string $name,
		SubForm|TypeInterface|TypesSwitcher $type,
		bool $required = false
	): Field {
		$field = $this->field($name)->type($type);

		if ($required) {
			$field->required();
		}

		return $field;
	}
}
