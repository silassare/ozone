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

use OZONE\Core\FS\Pdf\DompdfHtmlToPdf;
use OZONE\Core\FS\Pdf\Interfaces\HtmlToPdfInterface;
use OZONE\Core\FS\Pdf\ProgramHtmlToPdf;
use OZONE\Core\Services\QRCode\BuiltinQRCodeEncoder;
use OZONE\Core\Services\QRCode\Interfaces\QRCodeEncoderInterface;

return [
	/**
	 * QR code encoder class.
	 *
	 * Must implement {@see QRCodeEncoderInterface}.
	 * Swap this to plug in a third-party encoder (e.g. endroid/qr-code).
	 */
	'OZ_QR_CODE_ENCODER'    => BuiltinQRCodeEncoder::class,

	/**
	 * What turns a document drawn as HTML into a PDF (`OZONE\Core\FS\Pdf\Pdf`).
	 *
	 * Must implement {@see HtmlToPdfInterface}. dompdf by default, in PHP, which needs nothing but the
	 * `dompdf/dompdf` package; {@see ProgramHtmlToPdf} hands the HTML to the program named below, a
	 * headless browser a project declares where it runs one.
	 *
	 * @default DompdfHtmlToPdf::class
	 */
	'OZ_HTML_TO_PDF'         => DompdfHtmlToPdf::class,

	/**
	 * The program of `oz.programs` {@see ProgramHtmlToPdf} hands the HTML to.
	 *
	 * @default 'html-to-pdf'
	 */
	'OZ_HTML_TO_PDF_PROGRAM' => 'html-to-pdf',
];
