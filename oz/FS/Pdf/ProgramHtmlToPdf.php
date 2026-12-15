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

use Override;
use OZONE\Core\App\Settings;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\FS\Pdf\Interfaces\HtmlToPdfInterface;
use OZONE\Core\Programs\Program;

/**
 * Class ProgramHtmlToPdf.
 *
 * The PDF made by a program the project declares in `oz.programs`, under the name
 * `OZ_HTML_TO_PDF_PROGRAM` gives: a headless browser, which reads CSS as the page's own readers do.
 * OZone runs no such program itself and needs none; a project, or a plugin, declares it.
 *
 * The request is `{"html": "...", "page": {"size": "A4", "landscape": false}}`, the answer
 * `{"pdf": "<base64>"}`; an answer that is no PDF is a failure, never a file.
 */
final readonly class ProgramHtmlToPdf implements HtmlToPdfInterface
{
	public function __construct(private Program $program) {}

	#[Override]
	public static function instance(): static
	{
		return new static(Program::get((string) Settings::get('oz.utils', 'OZ_HTML_TO_PDF_PROGRAM')));
	}

	#[Override]
	public function convert(string $html, PdfPage $page): string
	{
		$answer = $this->program->call((string) \json_encode(
			['html' => $html, 'page' => $page->toArray()],
			\JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR
		))->answer;

		$encoded = $answer->pdf ?? null;
		$bytes   = (\is_string($encoded) ? \base64_decode($encoded, true) : false) ?: '';

		if (!\str_starts_with($bytes, Pdf::MAGIC)) {
			throw new RuntimeException(\sprintf(
				'The program "%s" answered no PDF: its answer must be {"pdf": "<base64>"}.',
				$this->program->name
			));
		}

		return $bytes;
	}
}
