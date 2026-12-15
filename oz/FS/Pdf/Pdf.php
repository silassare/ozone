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

use OZONE\Core\App\Settings;
use OZONE\Core\Db\OZFile;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\FS\FS;
use OZONE\Core\FS\Pdf\Interfaces\HtmlToPdfInterface;

/**
 * Class Pdf.
 *
 * A document drawn as HTML made a PDF by the converter `OZ_HTML_TO_PDF` names, and kept as a file of
 * the project's storage: what a caller hands on is the file, by its id.
 */
final class Pdf
{
	/** How every PDF starts (ISO 32000-1, 7.5.2). */
	public const string MAGIC = '%PDF-';

	public const string MIME = 'application/pdf';

	/**
	 * The converter the settings name.
	 */
	public static function converter(): HtmlToPdfInterface
	{
		$class = Settings::get('oz.utils', 'OZ_HTML_TO_PDF');

		if (!\is_string($class) || !\is_subclass_of($class, HtmlToPdfInterface::class)) {
			throw new RuntimeException(\sprintf(
				'The HTML to PDF converter "%s" (OZ_HTML_TO_PDF) must implement "%s".',
				\is_string($class) ? $class : \get_debug_type($class),
				HtmlToPdfInterface::class
			));
		}

		return $class::instance();
	}

	/**
	 * The PDF of a document, saved as a file of a storage.
	 *
	 * @param string $html     a whole HTML document
	 * @param string $filename the file's name, as it is offered for download
	 * @param string $storage  the storage it is kept in
	 */
	public static function fromHtml(
		string $html,
		string $filename,
		?PdfPage $page = null,
		string $storage = FS::DEFAULT_STORAGE,
		?HtmlToPdfInterface $converter = null,
	): OZFile {
		$bytes = ($converter ?? self::converter())->convert($html, $page ?? new PdfPage());

		if (!\str_starts_with($bytes, self::MAGIC)) {
			throw new RuntimeException('The converter answered something that is no PDF.');
		}

		$file = FS::getStorage($storage)->saveRaw($bytes, self::MIME, $filename);

		$file->save();

		return $file;
	}
}
