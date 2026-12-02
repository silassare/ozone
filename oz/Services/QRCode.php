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

namespace OZONE\Core\Services;

use Gobl\DBAL\Types\TypeInt;
use Gobl\DBAL\Types\TypeString;
use OpenApi\Annotations\MediaType;
use Override;
use OZONE\Core\App\Context;
use OZONE\Core\App\Keys;
use OZONE\Core\App\Service;
use OZONE\Core\App\Settings;
use OZONE\Core\Exceptions\NotFoundException;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Forms\Form;
use OZONE\Core\Http\Body;
use OZONE\Core\Http\Response;
use OZONE\Core\Http\Uri;
use OZONE\Core\OZone;
use OZONE\Core\REST\ApiDoc;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;
use OZONE\Core\Scopes\ScopeKind;
use OZONE\Core\Services\QRCode\Interfaces\QRCodeEncoderInterface;

/**
 * Class QRCode.
 *
 * Two kinds of link to a QR code image, both drawn by `OZ_QR_CODE_ENCODER`:
 *
 * - {@see self::buildQrCodeUri()}: a key kept in the asking visitor's auth store, so only that
 *   session loads it. For what must stay private to the visitor, and what a page asks for through
 *   the link route (`OZ_QR_CODE_LINK_ROUTE_PATH`) for a value it computed itself.
 * - {@see self::buildSignedQrCodeUri()}: the data and its expiry carried by the URL and signed with
 *   the app secret, so whoever holds the link loads it, without a session: a mail read in an inbox, a
 *   document rendered by a job. The data is in the URL in clear, as it is in the image: never sign
 *   a secret into one.
 */
final class QRCode extends Service
{
	/**
	 * The branch of the session store holding one entry per key handed out.
	 */
	public const string STORE_BRANCH = 'oz.qr_code_cfg';

	public const string QR_CODE_KEY = 'oz_qr_code_key';

	public const string QR_CODE_ROUTE = 'oz:qr-code';

	public const string QR_CODE_SIGNED_ROUTE = 'oz:qr-code-signed';

	/** The API route a page calls for a link to a QR code of its own data, bound to its session. */
	public const string QR_CODE_LINK_ROUTE = 'oz:qr-code-link';

	/** The form fields of the link route: what the code holds, its module size and its quiet zone. */
	public const string FIELD_DATA = 'data';

	public const string FIELD_SIZE = 'size';

	public const string FIELD_MARGIN = 'margin';

	/** The route param holding the signature of a signed link. */
	public const string QR_CODE_SIG = 'oz_qr_code_sig';

	/** The route param holding the expiry of a signed link, a Unix time; 0 when it never expires. */
	public const string QR_CODE_EXP = 'oz_qr_code_exp';

	/** The query param holding the data of a signed link, base64url without padding. */
	public const string QR_CODE_DATA = 'd';

	/** The query param holding the module size of a signed link, in pixels. */
	public const string QR_CODE_SIZE = 's';

	/** The query param holding the quiet zone of a signed link, in modules. */
	public const string QR_CODE_MARGIN = 'm';

	/**
	 * The module sizes a link may ask for, in pixels: the image is drawn by whoever loads the link, so
	 * its cost is bounded here and not by the caller.
	 */
	public const int SIZE_MIN = 1;

	public const int SIZE_MAX = 20;

	/** The quiet zones a link may ask for, in modules. */
	public const int MARGIN_MIN = 0;

	public const int MARGIN_MAX = 8;

	/** The module size and the quiet zone of a link that names none: the encoder's own. */
	public const int SIZE_DEFAULT = 6;

	public const int MARGIN_DEFAULT = 2;

	/**
	 * The most data the link route takes, in bytes: what a version-40 symbol holds in byte mode at
	 * error correction level M, the built-in encoder's level. A page cannot ask for a code no
	 * encoder could draw, and the session store keeps nothing bigger.
	 */
	public const int DATA_MAX_BYTES = 2331;

	/**
	 * How long a cache may keep the image of a signed link that never expires: the image of one URL
	 * never changes.
	 */
	private const int SIGNED_MAX_AGE = 31536000;

	/**
	 * Gets a link to a QR code image that only the asking visitor's session loads: the data is kept
	 * in its auth store under a random key, and never leaves the server but as the image.
	 *
	 * @param string $data      what the code holds
	 * @param int    $expire_at a Unix time after which the link answers 404, or 0 for as long as the
	 *                          session lives
	 * @param int    $size      the module size in pixels, `SIZE_MIN` to `SIZE_MAX`
	 * @param int    $margin    the quiet zone in modules, `MARGIN_MIN` to `MARGIN_MAX`
	 *
	 * @throws RuntimeException when the size or the margin is out of bounds
	 */
	public static function buildQrCodeUri(
		Context $context,
		string $data,
		int $expire_at,
		int $size = self::SIZE_DEFAULT,
		int $margin = self::MARGIN_DEFAULT
	): Uri {
		self::assertInBounds($size, $margin);

		$qr_code_key = Keys::id32();

		$context->requireAuthStore()
			->entries(self::STORE_BRANCH)
			->set($qr_code_key, [
				'expire_at' => $expire_at,
				'data'      => $data,
				'size'      => $size,
				'margin'    => $margin,
			]);

		return $context->buildRouteUri(self::QR_CODE_ROUTE, [
			self::QR_CODE_KEY => $qr_code_key,
		]);
	}

	/**
	 * Returns a response with the qrcode image.
	 *
	 * @throws NotFoundException
	 */
	public static function generateQrCodeImage(Context $context, string $qr_code_key): Response
	{
		$response = $context->getResponse();
		$data     = $context->requireAuthStore()
			->entries(self::STORE_BRANCH)
			->get($qr_code_key);

		if (empty($data)) {
			throw new NotFoundException();
		}

		$expire_at = $data['expire_at'];

		if ($expire_at && $expire_at < \time()) {
			throw new NotFoundException('OZ_QR_CODE_HAS_EXPIRED');
		}

		// an entry kept before the size and the margin were: the encoder's own
		$size   = $data['size'] ?? null;
		$margin = $data['margin'] ?? null;

		return self::pngResponse(
			$response,
			$data['data'],
			\is_int($size) ? $size : null,
			\is_int($margin) ? $margin : null
		);
	}

	/**
	 * Answers a link to a QR code of the posted data, bound to the caller's session: what a page
	 * shows for a value it computed itself. The session's link and not a signed one, so another
	 * site cannot use this one to draw codes of its choosing under its name.
	 */
	public static function issueQrCodeLink(RouteInfo $ri): Response
	{
		$fd   = $ri->getCleanFormData();
		$uri  = self::buildQrCodeUri(
			$ri->getContext(),
			(string) $fd->get(self::FIELD_DATA),
			0,
			(int) $fd->get(self::FIELD_SIZE, self::SIZE_DEFAULT),
			(int) $fd->get(self::FIELD_MARGIN, self::MARGIN_DEFAULT)
		);
		$self = new self($ri);

		$self->json()
			->setDone()
			->setData(['link' => (string) $uri]);

		return $self->respond();
	}

	/**
	 * Gets a link to a QR code image that loads without a session: the data and the expiry are in
	 * the URL, signed with the app secret.
	 *
	 * The expiry has no default: a caller says how long the link lives, or `null` for a link that
	 * never expires (a printed badge, a mail kept for years).
	 *
	 * The image is a route of the API alone, so a context that does not serve it -- a web scope's
	 * page, a message drawn there -- has the link built on the project's API scope, at its address
	 * (`OZ_API_SCOPE`, {@see ScopeKind::projectScope()}).
	 *
	 * @param string   $data      what the code holds; it is readable in the URL
	 * @param null|int $expire_at a Unix time after which the link answers 404, or null for never
	 * @param int      $size      the module size in pixels, `SIZE_MIN` to `SIZE_MAX`
	 * @param int      $margin    the quiet zone in modules, `MARGIN_MIN` to `MARGIN_MAX`
	 *
	 * @throws RuntimeException when the size or the margin is out of bounds
	 */
	public static function buildSignedQrCodeUri(
		Context $context,
		string $data,
		?int $expire_at,
		int $size = self::SIZE_DEFAULT,
		int $margin = self::MARGIN_DEFAULT
	): Uri {
		self::assertInBounds($size, $margin);

		$exp    = $expire_at ?? 0;
		$params = [
			self::QR_CODE_SIG => self::sign($data, $exp, $size, $margin),
			self::QR_CODE_EXP => (string) $exp,
		];
		$query  = [
			self::QR_CODE_DATA   => \rtrim(\strtr(\base64_encode($data), '+/', '-_'), '='),
			self::QR_CODE_SIZE   => (string) $size,
			self::QR_CODE_MARGIN => (string) $margin,
		];

		if (null !== $context->getRouter()->getRoute(self::QR_CODE_SIGNED_ROUTE)) {
			return $context->buildRouteUri(self::QR_CODE_SIGNED_ROUTE, $params, $query);
		}

		return OZone::inScope(
			ScopeKind::API->projectScope(Settings::get('oz.request', 'OZ_API_SCOPE'), 'oz.request.OZ_API_SCOPE'),
			static fn (): Uri => Context::atScopeOrigin()
				->buildRouteUri(self::QR_CODE_SIGNED_ROUTE, $params, $query)
		);
	}

	/**
	 * Returns the image of a signed link: 404 when its data was not signed by this app, was changed,
	 * or has expired.
	 *
	 * @throws NotFoundException
	 */
	public static function generateSignedQrCodeImage(Context $context, string $sig, string $exp): Response
	{
		$request = $context->getRequest();
		$raw     = $request->getQueryParam(self::QR_CODE_DATA);
		$size    = $request->getQueryParam(self::QR_CODE_SIZE);
		$margin  = $request->getQueryParam(self::QR_CODE_MARGIN);

		if (
			!\is_string($raw)
			|| !\is_string($size) || !\ctype_digit($size)
			|| !\is_string($margin) || !\ctype_digit($margin)
		) {
			throw new NotFoundException();
		}

		$size   = (int) $size;
		$margin = (int) $margin;
		$data   = \base64_decode(\strtr($raw, '-_', '+/'), true);

		if (
			false === $data
			|| !self::inBounds($size, $margin)
			|| !\hash_equals(self::sign($data, (int) $exp, $size, $margin), $sig)
		) {
			throw new NotFoundException();
		}

		$expire_at = (int) $exp;
		$now       = \time();

		if ($expire_at && $expire_at < $now) {
			throw new NotFoundException('OZ_QR_CODE_HAS_EXPIRED');
		}

		$max_age = $expire_at ? $expire_at - $now : self::SIGNED_MAX_AGE;

		return self::pngResponse($context->getResponse(), $data, $size, $margin)
			->withHeader('Cache-Control', 'public, max-age=' . $max_age . ', immutable');
	}

	#[Override]
	public static function registerRoutes(Router $router): void
	{
		$route_path = Settings::get('oz.paths', 'OZ_QR_CODE_ROUTE_PATH');

		$router
			->get($route_path, static fn (RouteInfo $ri) => self::generateQrCodeImage(
				$ri->getContext(),
				$ri->param(self::QR_CODE_KEY)
			))
			->name(self::QR_CODE_ROUTE)
			->param(self::QR_CODE_KEY, '[a-z0-9]{32}');

		$signed_path = Settings::get('oz.paths', 'OZ_QR_CODE_SIGNED_ROUTE_PATH');

		$router
			->get($signed_path, static fn (RouteInfo $ri) => self::generateSignedQrCodeImage(
				$ri->getContext(),
				$ri->param(self::QR_CODE_SIG),
				$ri->param(self::QR_CODE_EXP)
			))
			->name(self::QR_CODE_SIGNED_ROUTE)
			->param(self::QR_CODE_SIG, '[a-f0-9]{64}')
			->param(self::QR_CODE_EXP, '[0-9]{1,12}');

		$router
			->post(Settings::get('oz.paths', 'OZ_QR_CODE_LINK_ROUTE_PATH'), self::issueQrCodeLink(...))
			->name(self::QR_CODE_LINK_ROUTE)
			->form(self::linkForm(...));
	}

	/**
	 * The form of the link route: the data, required, and the size and the margin within their
	 * bounds, the encoder's own when left out.
	 */
	public static function linkForm(): Form
	{
		$form = new Form();

		$form->field(self::FIELD_DATA)->type(new TypeString(1, self::DATA_MAX_BYTES))->required(true);
		$form->field(self::FIELD_SIZE)->type(new TypeInt(self::SIZE_MIN, self::SIZE_MAX));
		$form->field(self::FIELD_MARGIN)->type(new TypeInt(self::MARGIN_MIN, self::MARGIN_MAX));

		return $form;
	}

	/**
	 * The signature of a signed link: an HMAC of its expiry, size, margin and data, keyed by the app
	 * secret and prefixed with what it signs, so it is never valid for another use of the same secret.
	 * The data is last: the fields before it are digits, so no two links sign the same string.
	 */
	private static function sign(string $data, int $exp, int $size, int $margin): string
	{
		return \hash_hmac(
			'sha256',
			'oz:qr-code:' . $exp . ':' . $size . ':' . $margin . ':' . $data,
			Keys::secret()
		);
	}

	/**
	 * Whether a link's size and margin are within what the service draws.
	 */
	private static function inBounds(int $size, int $margin): bool
	{
		return $size >= self::SIZE_MIN && $size <= self::SIZE_MAX
			&& $margin >= self::MARGIN_MIN && $margin <= self::MARGIN_MAX;
	}

	/**
	 * @throws RuntimeException when the size or the margin is out of bounds
	 */
	private static function assertInBounds(int $size, int $margin): void
	{
		if (!self::inBounds($size, $margin)) {
			throw new RuntimeException(\sprintf(
				'A QR code takes a size from %d to %d and a margin from %d to %d, not %d and %d.',
				self::SIZE_MIN,
				self::SIZE_MAX,
				self::MARGIN_MIN,
				self::MARGIN_MAX,
				$size,
				$margin
			));
		}
	}

	/**
	 * The response carrying the PNG of `$data`, drawn by `OZ_QR_CODE_ENCODER`; the encoder's own
	 * size and margin when none is given.
	 */
	private static function pngResponse(
		Response $response,
		string $data,
		?int $size = null,
		?int $margin = null
	): Response {
		$class = Settings::get('oz.utils', 'OZ_QR_CODE_ENCODER');

		if (!\is_subclass_of($class, QRCodeEncoderInterface::class)) {
			throw new RuntimeException(\sprintf(
				'QR code encoder "%s" must implement "%s".',
				$class,
				QRCodeEncoderInterface::class,
			));
		}

		/** @var class-string<QRCodeEncoderInterface> $class */
		$encoder = $class::instance();
		$png     = null === $size || null === $margin
			? $encoder->encode($data)
			: $encoder->encode($data, $size, $margin);
		$file    = \tmpfile();

		if (false === $file) {
			throw new RuntimeException('Unable to open a temporary file for the QR code image.');
		}

		\fwrite($file, $png);
		\rewind($file);

		return $response->withHeader('Content-type', 'image/png')
			->withBody(new Body($file));
	}

	#[Override]
	public static function apiDoc(ApiDoc $doc): void
	{
		$tag = $doc->addTag('Assets', 'Static asset generation endpoints.');
		$doc->addOperationFromRoute(
			self::QR_CODE_ROUTE,
			'GET',
			'Get QR Code Image',
			[
				$doc->response(200, 'PNG QR code image.', [
					'image/png' => new MediaType([
						'schema' => $doc->type('string', null, ['format' => 'binary']),
					]),
				]),
			],
			[
				'tags'        => [$tag->name],
				'operationId' => 'Assets.qrCode',
				'description' => 'Get a QR code image for the given key.',
			]
		);
		$doc->addOperationFromRoute(
			self::QR_CODE_LINK_ROUTE,
			'POST',
			'Get a QR Code Link',
			[
				$doc->success(['link' => $doc->string('The link to the QR code image, loaded by this session only.')]),
			],
			[
				'tags'        => [$tag->name],
				'operationId' => 'Assets.qrCodeLink',
				'description' => 'Get a link to a QR code image of the posted data, bound to the caller\'s'
					. ' session: only that session loads it, for as long as it lives.',
			]
		);
		$doc->addOperationFromRoute(
			self::QR_CODE_SIGNED_ROUTE,
			'GET',
			'Get a Signed QR Code Image',
			[
				$doc->response(200, 'PNG QR code image.', [
					'image/png' => new MediaType([
						'schema' => $doc->type('string', null, ['format' => 'binary']),
					]),
				]),
			],
			[
				'tags'        => [$tag->name],
				'operationId' => 'Assets.qrCodeSigned',
				'description' => 'Get the QR code image of a signed link, without a session. The data'
					. ' is in the `' . self::QR_CODE_DATA . '` query parameter (base64url), the module size'
					. ' in `' . self::QR_CODE_SIZE . '` and the quiet zone in `' . self::QR_CODE_MARGIN . '`,'
					. ' all signed; the link answers 404 when it was changed or has expired.',
			]
		);
	}
}
