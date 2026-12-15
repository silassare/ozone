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

namespace OZONE\Core\FS\Pdf;

use OZONE\Core\Exceptions\RuntimeException;

/**
 * Class PdfPage.
 *
 * The page a PDF is laid on: its size, by the name every converter knows, and its orientation.
 */
final readonly class PdfPage
{
	/** The page sizes every converter OZone ships knows by name. */
	public const array SIZES = ['A3', 'A4', 'A5', 'letter', 'legal'];

	public function __construct(
		public string $size = 'A4',
		public bool $landscape = false,
	) {
		if (!\in_array($size, self::SIZES, true)) {
			throw new RuntimeException(\sprintf(
				'"%s" is not a page size: %s.',
				$size,
				\implode(', ', self::SIZES)
			));
		}
	}

	/**
	 * As it is sent to a program.
	 *
	 * @return array{size: string, landscape: bool}
	 */
	public function toArray(): array
	{
		return ['size' => $this->size, 'landscape' => $this->landscape];
	}
}
