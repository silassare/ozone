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
use Gobl\DBAL\Types\TypeDate;
use Gobl\DBAL\Types\TypeJson;
use Gobl\ORM\ORMUniversalType;
use JsonException;
use Override;

/**
 * Class TypeDateRange.
 *
 * Two dates, `{start, end}`, each checked as a {@see TypeDate} with the range's {@see self::min()}
 * and {@see self::max()}, the end never before the start and the two at most
 * {@see self::maxSpan()} apart. Each is kept as the Unix timestamp it validated to, as a date column
 * keeps it, and the pair is stored as JSON.
 *
 * @extends Type<mixed, null|array{start: string, end: string}>
 */
class TypeDateRange extends Type
{
	public const string NAME = 'daterange';

	/**
	 * TypeDateRange constructor.
	 *
	 * @throws TypesException
	 */
	public function __construct()
	{
		$base = new TypeJson();
		$base->jsonOf(ORMUniversalType::MAP);

		parent::__construct($base);
	}

	/**
	 * The earliest date either end may be, as {@see TypeDate::min()} takes it.
	 *
	 * @return $this
	 *
	 * @throws TypesException when it is not a date
	 */
	public function min(int|string $min): static
	{
		new TypeDate()->min($min);

		return $this->setOption('min', $min);
	}

	/**
	 * The latest date either end may be, as {@see TypeDate::max()} takes it.
	 *
	 * @return $this
	 *
	 * @throws TypesException when it is not a date
	 */
	public function max(int|string $max): static
	{
		new TypeDate()->max($max);

		return $this->setOption('max', $max);
	}

	/**
	 * The longest a range may be, in seconds from its start to its end.
	 *
	 * @return $this
	 *
	 * @throws TypesException
	 */
	public function maxSpan(int $seconds): static
	{
		if ($seconds < 0) {
			throw new TypesException('A date range cannot be shorter than nothing.');
		}

		return $this->setOption('max_span', $seconds);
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

	/**
	 * @throws TypesException
	 */
	#[Override]
	public function configure(array $options): static
	{
		if (isset($options['min']) && (\is_int($options['min']) || \is_string($options['min']))) {
			$this->min($options['min']);
		}

		if (isset($options['max']) && (\is_int($options['max']) || \is_string($options['max']))) {
			$this->max($options['max']);
		}

		if (isset($options['max_span'])) {
			$this->maxSpan((int) $options['max_span']);
		}

		return parent::configure($options);
	}

	/**
	 * @throws TypesException
	 */
	#[Override]
	protected function runValidation(ValidationSubjectInterface $subject): void
	{
		$value = $subject->getUnsafeValue();

		if (null === $value || '' === $value) {
			$value = $this->getDefault();

			if (null === $value) {
				$this->isNullable()
					? $subject->accept(null)
					: $subject->reject(new TypesInvalidValueException('OZ_FIELD_DATE_RANGE_INVALID'));

				return;
			}
		}

		$debug = ['value' => $value];

		if (\is_string($value)) {
			try {
				$value = \json_decode($value, true, 2, \JSON_THROW_ON_ERROR);
			} catch (JsonException) {
				$subject->reject(new TypesInvalidValueException('OZ_FIELD_DATE_RANGE_INVALID', $debug));

				return;
			}
		}

		if (!\is_array($value) || !isset($value['start'], $value['end'])) {
			$subject->reject(new TypesInvalidValueException('OZ_FIELD_DATE_RANGE_INVALID', $debug));

			return;
		}

		$date = new TypeDate();
		$min  = $this->getOption('min');
		$max  = $this->getOption('max');

		if (\is_int($min) || \is_string($min)) {
			$date->min($min);
		}

		if (\is_int($max) || \is_string($max)) {
			$date->max($max);
		}

		try {
			$start = (string) $date->validate($value['start'])->getCleanValue();
			$end   = (string) $date->validate($value['end'])->getCleanValue();
		} catch (TypesInvalidValueException $e) {
			$subject->reject(new TypesInvalidValueException('OZ_FIELD_DATE_RANGE_INVALID', $debug, $e));

			return;
		}

		if ((int) $end < (int) $start) {
			$subject->reject(new TypesInvalidValueException('OZ_FIELD_DATE_RANGE_REVERSED', $debug));

			return;
		}

		$span = $this->getOption('max_span');

		if (\is_int($span) && (int) $end - (int) $start > $span) {
			$subject->reject(new TypesInvalidValueException('OZ_FIELD_DATE_RANGE_TOO_LONG', $debug));

			return;
		}

		$subject->accept(['start' => $start, 'end' => $end]);
	}
}
