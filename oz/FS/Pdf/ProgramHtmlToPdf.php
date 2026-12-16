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
 * The request is `{"html": "...", "page": {"size": "A4", "landscape": false}}`, with `base`, the
 * absolute address the document's relative addresses are read against, when one is given, and the
 * members a caller adds for a program that reads more (`$extra`); the answer is
 * `{"pdf": "<base64>"}`, and an answer that is no PDF is a failure, never a file.
 */
final readonly class ProgramHtmlToPdf implements HtmlToPdfInterface
{
	/** The members of the request this class writes itself, which `$extra` may not name. */
	public const array RESERVED = ['html', 'page', 'base'];

	/**
	 * @param array<string, mixed> $extra members added to every request, beside `html`, `page` and
	 *                                    `base`
	 * @param null|string          $base  the document's base address, an absolute http or https one
	 *                                    (the site's own), sent as `base`; none when null
	 */
	public function __construct(private Program $program, private array $extra = [], private ?string $base = null)
	{
		if (null !== $base && 1 !== \preg_match('~^https?://[^/?#\s]+(?:[/?#]\S*)?$~i', $base)) {
			throw new RuntimeException(\sprintf(
				'The base address "%s" of a request to the program "%s" is not an absolute http or https address.',
				$base,
				$program->name
			));
		}

		$reserved = \array_intersect(\array_keys($extra), self::RESERVED);

		if ([] !== $reserved) {
			throw new RuntimeException(\sprintf(
				'The members "%s" of a request to the program "%s" are written by the converter itself.',
				\implode('", "', $reserved),
				$program->name
			));
		}
	}

	#[Override]
	public static function instance(): static
	{
		return new static(Program::get((string) Settings::get('oz.utils', 'OZ_HTML_TO_PDF_PROGRAM')));
	}

	#[Override]
	public function convert(string $html, PdfPage $page): string
	{
		$answer = $this->program->call((string) \json_encode(
			['html' => $html, 'page' => $page->toArray()]
				+ (null === $this->base ? [] : ['base' => $this->base])
				+ $this->extra,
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
