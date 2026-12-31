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
use OZONE\Core\Lang\I18nMessage;

/**
 * Class TypeColor.
 *
 * A color as `#rrggbb`, or `#rrggbbaa` where {@see self::alpha()} allows it, kept in lower case so two
 * spellings of one color are one value. A {@see self::palette()} narrows it to the colors listed, each
 * of which may carry a label, for a client to name it by.
 *
 * @psalm-type PaletteLabel = array{text: string, data: array}
 * @psalm-type PaletteLabelGiven = array{text: string, data?: array}|I18nMessage|string
 * @psalm-type PaletteGiven = string|array{color: string, label?: null|PaletteLabelGiven}
 * @psalm-type PaletteEntry = string|array{color: string, label: PaletteLabel}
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
	 * An entry is a color, or `['color' => '#1c7f84', 'label' => 'TEAL']` where the color has a name: a
	 * text or a key of the catalogs, which a client translates. A color listed twice is kept once, as
	 * first listed.
	 *
	 * @param list<PaletteGiven> $colors
	 *
	 * @return $this
	 *
	 * @throws TypesException when a listed color is not one, or its label is not a text
	 */
	public function palette(array $colors): static
	{
		$palette = [];

		foreach ($colors as $entry) {
			$label = \is_array($entry) ? ($entry['label'] ?? null) : null;
			$color = \strtolower(\trim((string) (\is_array($entry) ? ($entry['color'] ?? '') : $entry)));

			if (1 !== \preg_match(self::COLOR_REG, $color)) {
				throw new TypesException(\sprintf('"%s" is not a color: #rrggbb or #rrggbbaa.', $color));
			}

			$palette[$color] ??= null === $label
				? $color
				: ['color' => $color, 'label' => self::label($color, $label)->toArray()];
		}

		return $this->setOption('palette', \array_values($palette));
	}

	/**
	 * The colors {@see self::palette()} accepts, without their labels.
	 *
	 * @return list<string>
	 */
	public function colors(): array
	{
		/** @var list<PaletteEntry> $palette */
		$palette = (array) $this->getOption('palette', []);

		return \array_map(static fn ($entry) => \is_array($entry) ? $entry['color'] : $entry, $palette);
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

			$palette = $this->colors();

			if ([] !== $palette && !\in_array($value, $palette, true)) {
				$subject->reject(new TypesInvalidValueException('OZ_FIELD_COLOR_NOT_ALLOWED', $debug));

				return;
			}
		}

		$subject->accept($value);
	}

	/**
	 * The label of a color, from any of the forms it is given in: a message as it was exported included.
	 *
	 * @throws TypesException
	 */
	private static function label(string $color, mixed $label): I18nMessage
	{
		if ($label instanceof I18nMessage) {
			return $label;
		}

		$text = \is_array($label) ? ($label['text'] ?? null) : $label;
		$data = \is_array($label) ? ($label['data'] ?? []) : [];

		if (!\is_string($text) || '' === $text || !\is_array($data)) {
			throw new TypesException(\sprintf('The label of the color "%s" is not a text.', $color));
		}

		return new I18nMessage($text, $data);
	}
}
