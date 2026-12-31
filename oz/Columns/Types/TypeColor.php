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
use Gobl\DBAL\Types\TypeString;
use Override;

/**
 * Class TypeColor.
 *
 * A color as `#rrggbb`, or `#rrggbbaa` where {@see self::alpha()} allows it, kept in lower case so two
 * spellings of one color are one value. A {@see self::palette()} narrows it to the colors listed.
 *
 * @extends Type<mixed, null|string>
 */
class TypeColor extends Type
{
	public const string NAME = 'color';

	/**
	 * A color with its alpha or without: what a palette may list, whatever the type allows.
	 */
	private const string COLOR_REG = '~^#[0-9a-f]{6}([0-9a-f]{2})?$~';

	/**
	 * TypeColor constructor.
	 *
	 * @throws TypesException
	 */
	public function __construct()
	{
		parent::__construct(new TypeString(7, 9));
	}

	/**
	 * Accepts a color with its alpha, `#rrggbbaa`, beside `#rrggbb`.
	 *
	 * @return $this
	 */
	public function alpha(bool $alpha = true): static
	{
		return $this->setOption('alpha', $alpha);
	}

	/**
	 * Accepts only the colors listed. An empty list lifts the restriction.
	 *
	 * @param list<string> $colors
	 *
	 * @return $this
	 *
	 * @throws TypesException when a listed color is not one
	 */
	public function palette(array $colors): static
	{
		$palette = [];

		foreach ($colors as $color) {
			$color = \strtolower(\trim((string) $color));

			if (1 !== \preg_match(self::COLOR_REG, $color)) {
				throw new TypesException(\sprintf('"%s" is not a color: #rrggbb or #rrggbbaa.', $color));
			}

			$palette[] = $color;
		}

		return $this->setOption('palette', \array_values(\array_unique($palette)));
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
		if (isset($options['alpha'])) {
			$this->alpha((bool) $options['alpha']);
		}

		if (isset($options['palette']) && \is_array($options['palette'])) {
			$this->palette(\array_values($options['palette']));
		}

		return parent::configure($options);
	}

	#[Override]
	protected function runValidation(ValidationSubjectInterface $subject): void
	{
		$value = $subject->getUnsafeValue();

		try {
			$value = $this->base_type->validate(\is_string($value) ? \strtolower(\trim($value)) : $value)
				->getCleanValue();
		} catch (TypesInvalidValueException $e) {
			$subject->reject(new TypesInvalidValueException('OZ_FIELD_COLOR_INVALID', null, $e));

			return;
		}

		if (null !== $value && '' !== $value) {
			$debug = ['value' => $value];
			$reg   = $this->getOption('alpha', false) ? self::COLOR_REG : '~^#[0-9a-f]{6}$~';

			if (1 !== \preg_match($reg, $value)) {
				$subject->reject(new TypesInvalidValueException('OZ_FIELD_COLOR_INVALID', $debug));

				return;
			}

			$palette = (array) $this->getOption('palette', []);

			if ([] !== $palette && !\in_array($value, $palette, true)) {
				$subject->reject(new TypesInvalidValueException('OZ_FIELD_COLOR_NOT_ALLOWED', $debug));

				return;
			}
		}

		$subject->accept($value);
	}
}
