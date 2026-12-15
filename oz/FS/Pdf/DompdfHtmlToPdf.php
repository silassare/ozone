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

use Dompdf\Dompdf;
use Dompdf\Options;
use Override;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\FS\Pdf\Interfaces\HtmlToPdfInterface;

/**
 * Class DompdfHtmlToPdf.
 *
 * The PDF made in PHP by dompdf (`dompdf/dompdf`, a `suggest`): what a project without a program to
 * convert with uses, a project with Node switched off among them. Its CSS is narrower than a
 * browser's, which is the price of needing nothing else.
 *
 * Strict as dompdf's own defaults are, and said here so a change of them upstream is not followed:
 * it fetches nothing remote, runs no PHP and no script found in the document, and reads no local
 * file but its own fonts.
 */
final class DompdfHtmlToPdf implements HtmlToPdfInterface
{
	#[Override]
	public static function instance(): static
	{
		return new static();
	}

	#[Override]
	public function convert(string $html, PdfPage $page): string
	{
		if (!\class_exists(Dompdf::class)) {
			throw new RuntimeException(\sprintf(
				'Making a PDF in PHP needs dompdf: `composer require dompdf/dompdf`, or name another converter'
					. ' in OZ_HTML_TO_PDF (%s).',
				self::class
			));
		}

		$options = new Options();

		$options->setIsRemoteEnabled(false);
		$options->setIsPhpEnabled(false);
		$options->setIsJavascriptEnabled(false);

		$pdf = new Dompdf($options);

		$pdf->loadHtml($html, 'UTF-8');
		$pdf->setPaper($page->size, $page->landscape ? 'landscape' : 'portrait');
		$pdf->render();

		$bytes = $pdf->output();

		if (null === $bytes || '' === $bytes) {
			throw new RuntimeException('dompdf made no PDF of the document.');
		}

		return $bytes;
	}
}
