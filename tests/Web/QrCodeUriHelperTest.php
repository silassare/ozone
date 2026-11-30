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

namespace OZONE\Tests\Web;

use Blate\Blate;
use Override;
use OZONE\Core\App\Context;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Http\HTTPEnvironment;
use OZONE\Core\Services\QRCode;
use OZONE\Core\Services\QRCode\BuiltinQRCodeEncoder;
use OZONE\Core\Web\BlatePlugin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * A template prints a signed QR code link with `$qr_code_uri()`, and the image behind it loads.
 *
 * @internal
 */
#[CoversClass(BlatePlugin::class)]
final class QrCodeUriHelperTest extends TestCase
{
	private const string DATA = 'https://example.com/tickets/8812?seat=B12';

	#[Override]
	public static function setUpBeforeClass(): void
	{
		BlatePlugin::register();
	}

	public function testATemplatePrintsALinkWhoseImageLoadsWithTheSizeAndMarginItAskedFor(): void
	{
		[$target, $exp, $sig] = self::print('{$qr_code_uri(data, 600, 3, 4)}');

		$response = QRCode::generateSignedQrCodeImage(self::context($target), $sig, $exp);

		self::assertSame(BuiltinQRCodeEncoder::instance()->encode(self::DATA, 3, 4), (string) $response->getBody());
	}

	public function testTheDurationCountsFromWhenTheTemplateIsRendered(): void
	{
		$before  = \time();
		[, $exp] = self::print('{$qr_code_uri(data, 600)}');
		$after   = \time();

		self::assertGreaterThanOrEqual($before + 600, (int) $exp);
		self::assertLessThanOrEqual($after + 600, (int) $exp);
	}

	public function testWithoutADurationTheLinkNeverExpiresAndTakesTheEncodersDefaults(): void
	{
		[$target, $exp, $sig] = self::print('{$qr_code_uri(data)}');

		self::assertSame('0', $exp);

		$response = QRCode::generateSignedQrCodeImage(self::context($target), $sig, $exp);

		self::assertSame(BuiltinQRCodeEncoder::instance()->encode(self::DATA), (string) $response->getBody());
	}

	public function testADurationBelowOneSecondIsRefused(): void
	{
		$refused = 0;

		foreach ([0, -60] as $ttl) {
			try {
				self::print('{$qr_code_uri(data, ttl)}', ['ttl' => $ttl]);
				self::fail('A link valid for ' . $ttl . ' seconds was built.');
			} catch (Throwable $t) {
				// the template engine wraps what a helper throws
				for (; null !== $t && !$t instanceof RuntimeException; $t = $t->getPrevious());

				self::assertInstanceOf(RuntimeException::class, $t);
				self::assertStringContainsString('at least one second', $t->getMessage());
				++$refused;
			}
		}

		self::assertSame(2, $refused);
	}

	/**
	 * Renders a template with the data, and returns the printed link's target, expiry and signature.
	 *
	 * @param array<string, mixed> $data
	 *
	 * @return array{0: string, 1: string, 2: string}
	 */
	private static function print(string $template, array $data = []): array
	{
		$printed = Blate::fromString($template)->runGet([
			...$data,
			'data'                          => self::DATA,
			BlatePlugin::CONTEXT_INJECT_KEY => self::context('/'),
		]);

		// printed for HTML: the `&` between the query params is escaped
		$link = \html_entity_decode($printed, \ENT_QUOTES | \ENT_HTML5);

		self::assertSame(1, \preg_match('~(/[^?]*oz-qr-code-signed-(\d+)-([a-f0-9]{64})\.png\?.+)$~', $link, $m));

		return [$m[1], $m[2], $m[3]];
	}

	private static function context(string $target): Context
	{
		$query = (string) \parse_url($target, \PHP_URL_QUERY);

		return new Context(
			HTTPEnvironment::mock(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $target, 'QUERY_STRING' => $query]),
			null,
			Context::root()
		);
	}
}
