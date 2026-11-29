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

namespace OZONE\Tests\Services\QRCode;

use OZONE\Core\App\Context;
use OZONE\Core\App\Keys;
use OZONE\Core\Exceptions\NotFoundException;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Http\HTTPEnvironment;
use OZONE\Core\Http\Uri;
use OZONE\Core\Services\QRCode;
use OZONE\Core\Services\QRCode\BuiltinQRCodeEncoder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A signed QR code link loads without a session, and only as it was signed.
 *
 * The link is read by whoever holds it -- a mail client, a job rendering a document -- so what it
 * carries is checked against the format and not against the service's own reader: the signature is
 * recomputed here from its definition, and the data decoded here from base64url.
 *
 * @internal
 */
#[CoversClass(QRCode::class)]
final class QRCodeSignedLinkTest extends TestCase
{
	private const string DATA = 'https://example.com/tickets/8812?seat=B12&name=Yao%20K.';

	public function testTheLinkCarriesItsDataAndASignatureOfDataExpirySizeAndMargin(): void
	{
		$expire_at = \time() + 3600;
		$uri       = QRCode::buildSignedQrCodeUri(self::context('/'), self::DATA, $expire_at, 4, 3);
		[$exp, $sig, $data, $size, $margin] = self::parts($uri);

		self::assertSame((string) $expire_at, $exp);
		self::assertSame(self::DATA, $data);
		self::assertSame(['4', '3'], [$size, $margin]);
		self::assertSame(self::sig(self::DATA, $expire_at, 4, 3), $sig);
	}

	public function testTheSizeAndTheMarginReachTheEncoder(): void
	{
		$uri = QRCode::buildSignedQrCodeUri(self::context('/'), self::DATA, null, 3, 4);
		[$exp, $sig] = self::parts($uri);

		$response = QRCode::generateSignedQrCodeImage(self::context(self::target($uri)), $sig, $exp);

		self::assertSame(BuiltinQRCodeEncoder::instance()->encode(self::DATA, 3, 4), (string) $response->getBody());
	}

	public function testALinkWhoseSizeOrMarginWasChangedIsRefused(): void
	{
		$uri = QRCode::buildSignedQrCodeUri(self::context('/'), self::DATA, null, 3, 2);
		[$exp, $sig] = self::parts($uri);

		$refused = 0;

		foreach (['s=3' => 's=20', 'm=2' => 'm=8'] as $from => $to) {
			$changed = $uri->withQuery(\str_replace($from, $to, $uri->getQuery()));

			try {
				QRCode::generateSignedQrCodeImage(self::context(self::target($changed)), $sig, $exp);
				self::fail('A link with ' . $to . ' was served though it was signed with ' . $from . '.');
			} catch (NotFoundException) {
				++$refused;
			}
		}

		self::assertSame(2, $refused);
	}

	public function testASizeOrAMarginOutOfBoundsIsRefusedEvenWhenSigned(): void
	{
		// Signed with the app secret, as a link made by another version of the code could be: the
		// bound is checked where the image is drawn, not only where the link is built.
		$uri = self::context('/')->buildRouteUri(QRCode::QR_CODE_SIGNED_ROUTE, [
			QRCode::QR_CODE_SIG => self::sig(self::DATA, 0, 500, 2),
			QRCode::QR_CODE_EXP => '0',
		], [
			QRCode::QR_CODE_DATA   => self::b64url(self::DATA),
			QRCode::QR_CODE_SIZE   => '500',
			QRCode::QR_CODE_MARGIN => '2',
		]);

		$this->expectException(NotFoundException::class);
		QRCode::generateSignedQrCodeImage(self::context(self::target($uri)), self::sig(self::DATA, 0, 500, 2), '0');
	}

	public function testASizeOutOfBoundsIsRefusedWhenTheLinkIsBuilt(): void
	{
		$this->expectException(RuntimeException::class);
		QRCode::buildSignedQrCodeUri(self::context('/'), self::DATA, null, QRCode::SIGNED_SIZE_MAX + 1);
	}

	public function testALinkThatNeverExpiresLoadsWithoutASession(): void
	{
		$uri = QRCode::buildSignedQrCodeUri(self::context('/'), self::DATA, null);
		[$exp, $sig] = self::parts($uri);

		self::assertSame('0', $exp);

		// A context with no session: what a mail client fetching the image is.
		$response = QRCode::generateSignedQrCodeImage(self::context(self::target($uri)), $sig, $exp);

		self::assertSame('image/png', $response->getHeaderLine('Content-type'));
		self::assertSame('public, max-age=31536000, immutable', $response->getHeaderLine('Cache-Control'));
		// The defaults are the encoder's own.
		self::assertSame(BuiltinQRCodeEncoder::instance()->encode(self::DATA), (string) $response->getBody());
	}

	public function testALinkWhoseDataOrExpiryWasChangedIsRefused(): void
	{
		$uri = QRCode::buildSignedQrCodeUri(self::context('/'), self::DATA, null);
		[$exp, $sig] = self::parts($uri);

		$other = $uri->withQuery(QRCode::QR_CODE_DATA . '=' . self::b64url('https://example.com/tickets/1'));

		try {
			QRCode::generateSignedQrCodeImage(self::context(self::target($other)), $sig, $exp);
			self::fail('A link with other data was served.');
		} catch (NotFoundException) {
		}

		$this->expectException(NotFoundException::class);
		QRCode::generateSignedQrCodeImage(self::context(self::target($uri)), $sig, (string) (\time() + 60));
	}

	public function testAnExpiredLinkIsRefusedAndALiveOneIsCachedUntilItExpires(): void
	{
		$live = QRCode::buildSignedQrCodeUri(self::context('/'), self::DATA, \time() + 600);
		[$exp, $sig] = self::parts($live);

		$max_age = (int) \substr(
			QRCode::generateSignedQrCodeImage(self::context(self::target($live)), $sig, $exp)
				->getHeaderLine('Cache-Control'),
			\strlen('public, max-age=')
		);

		self::assertGreaterThan(590, $max_age);
		self::assertLessThanOrEqual(600, $max_age);

		$expired = QRCode::buildSignedQrCodeUri(self::context('/'), self::DATA, \time() - 60);
		[$exp, $sig] = self::parts($expired);

		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('OZ_QR_CODE_HAS_EXPIRED');
		QRCode::generateSignedQrCodeImage(self::context(self::target($expired)), $sig, $exp);
	}

	/**
	 * The signature of a link, from its definition.
	 */
	private static function sig(string $data, int $exp, int $size, int $margin): string
	{
		return \hash_hmac('sha256', 'oz:qr-code:' . $exp . ':' . $size . ':' . $margin . ':' . $data, Keys::secret());
	}

	/**
	 * The expiry, the signature, the decoded data, the size and the margin of a link.
	 *
	 * @return array{0: string, 1: string, 2: string, 3: string, 4: string}
	 */
	private static function parts(Uri $uri): array
	{
		self::assertSame(1, \preg_match('~oz-qr-code-signed-(\d+)-([a-f0-9]{64})\.png$~', $uri->getPath(), $m));
		\parse_str($uri->getQuery(), $query);
		self::assertIsString($query[QRCode::QR_CODE_DATA] ?? null);

		$data = \base64_decode(\strtr($query[QRCode::QR_CODE_DATA], '-_', '+/'), true);
		self::assertIsString($data);
		self::assertIsString($query[QRCode::QR_CODE_SIZE] ?? null);
		self::assertIsString($query[QRCode::QR_CODE_MARGIN] ?? null);

		return [$m[1], $m[2], $data, $query[QRCode::QR_CODE_SIZE], $query[QRCode::QR_CODE_MARGIN]];
	}

	private static function b64url(string $data): string
	{
		return \rtrim(\strtr(\base64_encode($data), '+/', '-_'), '=');
	}

	private static function target(Uri $uri): string
	{
		return $uri->getPath() . '?' . $uri->getQuery();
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
