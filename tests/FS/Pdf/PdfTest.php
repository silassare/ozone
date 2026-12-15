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

namespace OZONE\Tests\FS\Pdf;

use Dompdf\Dompdf;
use Override;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\FS\FS;
use OZONE\Core\FS\Pdf\DompdfHtmlToPdf;
use OZONE\Core\FS\Pdf\Pdf;
use OZONE\Core\FS\Pdf\PdfPage;
use OZONE\Core\FS\Pdf\ProgramHtmlToPdf;
use OZONE\Core\Programs\Enums\ProgramMode;
use OZONE\Core\Programs\Program;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class PdfTest.
 *
 * A document drawn as HTML, made a PDF by the converter the settings name and kept as a file. The
 * program converter is driven through the real program bridge, by a program standing for a headless
 * browser; dompdf where the package is installed.
 *
 * @internal
 */
#[CoversClass(DompdfHtmlToPdf::class)]
#[CoversClass(Pdf::class)]
#[CoversClass(PdfPage::class)]
#[CoversClass(ProgramHtmlToPdf::class)]
final class PdfTest extends TestCase
{
	private string $dir;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		$this->dir = \sys_get_temp_dir() . '/oz-pdf-' . \bin2hex(\random_bytes(4));

		\mkdir($this->dir);
	}

	#[Override]
	protected function tearDown(): void
	{
		\exec('rm -rf ' . \escapeshellarg($this->dir));

		parent::tearDown();
	}

	public function testTheDefaultConverterIsDompdfWhichNeedsNoProgram(): void
	{
		self::assertInstanceOf(DompdfHtmlToPdf::class, Pdf::converter());
	}

	/**
	 * The program is handed the HTML and the page, and what it answers is kept as a file.
	 */
	public function testAProgramsPdfIsKeptAsAFile(): void
	{
		$converter = new ProgramHtmlToPdf($this->program(
			// A PDF naming what it was asked, so the test reads that the request went through whole.
			'$r = json_decode(stream_get_contents(STDIN), true);'
				. ' echo json_encode(["pdf" => base64_encode("%PDF-1.7\n" . $r["page"]["size"]'
				. ' . ($r["page"]["landscape"] ? " landscape" : "") . "\n" . $r["html"] . "\n%%EOF\n")]);'
		));

		$file = Pdf::fromHtml('<p>Ticket</p>', 'ticket.pdf', new PdfPage('A5', true), FS::PRIVATE_STORAGE, $converter);

		self::assertNotNull($file->getID(), 'the file is saved');
		self::assertSame(Pdf::MIME, $file->getMime());
		self::assertSame(
			"%PDF-1.7\nA5 landscape\n<p>Ticket</p>\n%%EOF\n",
			(string) FS::getStorage(FS::PRIVATE_STORAGE)->getStream($file)
		);
	}

	public function testAProgramAnsweringNoPdfIsAFailure(): void
	{
		$converter = new ProgramHtmlToPdf($this->program('echo json_encode(["pdf" => base64_encode("<html>")]);'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('~answered no PDF~');

		$converter->convert('<p>x</p>', new PdfPage());
	}

	public function testAnUnknownPageSizeIsRefused(): void
	{
		$this->expectException(RuntimeException::class);

		new PdfPage('B7');
	}

	/**
	 * dompdf's PDF is one by its structure (ISO 32000-1, 7.5): a header, a cross-reference and the
	 * end-of-file marker; without the package, the failure says how to get it.
	 */
	public function testDompdfMakesAPdfOrSaysWhatItNeeds(): void
	{
		$converter = new DompdfHtmlToPdf();

		if (!\class_exists(Dompdf::class)) {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessageMatches('~composer require dompdf/dompdf~');
		}

		$bytes = $converter->convert('<!DOCTYPE html><html><body><h1>Ticket</h1></body></html>', new PdfPage());

		self::assertMatchesRegularExpression('~^%PDF-1\.\d~', $bytes);
		self::assertStringContainsString('startxref', $bytes);
		self::assertMatchesRegularExpression('~%%EOF\s*$~', $bytes);
	}

	private function program(string $code): Program
	{
		$script = $this->dir . '/pdf.php';

		\file_put_contents($script, '<?php ' . $code);

		return new Program('html-to-pdf', [\PHP_BINARY, $script], ProgramMode::SPAWN, 10.0, $this->dir);
	}
}
