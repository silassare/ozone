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

namespace OZONE\Core\FS\Pdf\Interfaces;

use OZONE\Core\App\Settings;
use OZONE\Core\FS\Pdf\PdfPage;

/**
 * Interface HtmlToPdfInterface.
 *
 * Turns a document already drawn as HTML into a PDF. The implementation is named in the
 * `OZ_HTML_TO_PDF` key of the `oz.utils` settings group, the swap point: OZone ships dompdf's, which
 * runs in PHP, and the program bridge's, which hands the HTML to a program the project declares (a
 * headless browser, where the project runs one).
 *
 * It converts and draws nothing: what the document looks like was decided by whoever drew the HTML.
 *
 * @see Settings
 */
interface HtmlToPdfInterface
{
	/**
	 * Creates an instance of the converter, from the settings it reads.
	 */
	public static function instance(): static;

	/**
	 * The PDF of a document, its bytes.
	 *
	 * @param string  $html a whole HTML document, its styles inline or in it
	 * @param PdfPage $page the page it is laid on
	 *
	 * @throws \OZONE\Core\Exceptions\RuntimeException when it cannot be converted
	 */
	public function convert(string $html, PdfPage $page): string;
}
