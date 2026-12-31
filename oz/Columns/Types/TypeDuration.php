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

namespace OZONE\Core\Columns\Types;

use Gobl\DBAL\Types\Exceptions\TypesException;
use Gobl\DBAL\Types\Exceptions\TypesInvalidValueException;
use Gobl\DBAL\Types\Interfaces\ValidationSubjectInterface;
use Gobl\DBAL\Types\Type;
use Gobl\DBAL\Types\TypeInt;
use Override;

/**
 * Class TypeDuration.
 *
 * A length of time in whole seconds, from `0`, between an optional {@see self::min()} and
 * {@see self::max()}.
 *
 * {@see self::units()} says which units a control offers to type it in (days, hours, minutes,
 * seconds; all of them when it says none). They are how a person writes the value, not a rule on it:
 * the value is seconds either way, and an API client may send any number of them.
 *
 * @extends Type<mixed, null|int>
 */
class TypeDuration extends Type
{
	public const string NAME = 'duration';

	/**
	 * The units a duration may be offered in, largest first, with their length in seconds.
	 */
	public const array UNITS = ['d' => 86400, 'h' => 3600, 'm' => 60, 's' => 1];

	/**
	 * TypeDuration constructor.
	 *
	 * @throws TypesException
	 */
	public function __construct()
	{
		parent::__construct(new TypeInt(0, null, true));
	}

	/**
	 * The shortest duration accepted, in seconds.
	 *
	 * @return $this
	 *
	 * @throws TypesException
	 */
	public function min(int $seconds): static
	{
		$max = $this->getOption('max');

		if ($seconds < 0 || (\is_int($max) && $seconds > $max)) {
			throw new TypesException(\sprintf('A duration of at least %s seconds cannot be accepted.', $seconds));
		}

		return $this->setOption('min', $seconds);
	}

	/**
	 * The longest duration accepted, in seconds.
	 *
	 * @return $this
	 *
	 * @throws TypesException
	 */
	public function max(int $seconds): static
	{
		$min = $this->getOption('min');

		if ($seconds < 0 || (\is_int($min) && $seconds < $min)) {
			throw new TypesException(\sprintf('A duration of at most %s seconds cannot be accepted.', $seconds));
		}

		return $this->setOption('max', $seconds);
	}

	/**
	 * The units a control offers, kept largest first whatever the order given.
	 *
	 * @param list<string> $units some of {@see self::UNITS}' keys
	 *
	 * @return $this
	 *
	 * @throws TypesException when one is not a unit, or none is given
	 */
	public function units(array $units): static
	{
		foreach ($units as $unit) {
			if (!\array_key_exists((string) $unit, self::UNITS)) {
				throw new TypesException(\sprintf('"%s" is not a unit of a duration: d, h, m or s.', $unit));
			}
		}

		if ([] === $units) {
			throw new TypesException('A duration is offered in one unit at least.');
		}

		$kept = \array_values(\array_filter(
			\array_keys(self::UNITS),
			static fn (string $unit): bool => \in_array($unit, $units, true)
		));

		return $this->setOption('units', $kept);
	}

	#[Override]
	public static function getInstance(array $options): static
	{
		return (new static())->configure($options);
	}

	#[Override]
	public function getName(): string
	{
		return self::NAME;
	}

	#[Override]
	public function default($default): static
	{
		$this->base_type->default($default);

		return parent::default($default);
	}

	/**
	 * @throws TypesException
	 */
	#[Override]
	public function configure(array $options): static
	{
		if (isset($options['min'])) {
			$this->min((int) $options['min']);
		}

		if (isset($options['max'])) {
			$this->max((int) $options['max']);
		}

		if (isset($options['units']) && \is_array($options['units'])) {
			$units = \array_map(static fn (mixed $unit): string => (string) $unit, $options['units']);

			$this->units(\array_values($units));
		}

		return parent::configure($options);
	}

	#[Override]
	protected function runValidation(ValidationSubjectInterface $subject): void
	{
		$value = $subject->getUnsafeValue();

		try {
			$value = $this->base_type->validate($value)->getCleanValue();
		} catch (TypesInvalidValueException $e) {
			$subject->reject(new TypesInvalidValueException('OZ_FIELD_DURATION_INVALID', null, $e));

			return;
		}

		if (null !== $value) {
			$value = (int) $value;
			$debug = ['value' => $value];
			$min   = $this->getOption('min');
			$max   = $this->getOption('max');

			if (\is_int($min) && $value < $min) {
				$subject->reject(new TypesInvalidValueException('OZ_FIELD_DURATION_TOO_SHORT', $debug));

				return;
			}

			if (\is_int($max) && $value > $max) {
				$subject->reject(new TypesInvalidValueException('OZ_FIELD_DURATION_TOO_LONG', $debug));

				return;
			}
		}

		$subject->accept($value);
	}
}
