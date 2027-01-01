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

namespace OZONE\Tests\Http;

use OZONE\Core\Http\Body;
use OZONE\Core\Http\Headers;
use OZONE\Core\Http\Request;
use OZONE\Core\Http\RequestBody;
use OZONE\Core\Http\Response;
use OZONE\Core\Http\ResponseEmitter;
use OZONE\Core\Http\Uri;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class ResponseEmitterTest.
 *
 * @internal
 */
#[CoversClass(ResponseEmitter::class)]
final class ResponseEmitterTest extends TestCase
{
	public function testAHeadRequestGetsTheHeadersOfAGetAndNoBody(): void
	{
		[$get, $get_body]   = self::send('GET');
		[$head, $head_body] = self::send('HEAD');

		self::assertSame('Hello World', $get_body);
		self::assertSame('', $head_body);
		self::assertSame($get->getStatusCode(), $head->getStatusCode());
		self::assertSame($get->getHeaders(), $head->getHeaders());
		self::assertSame('11', $head->getHeaderLine('Content-Length'));
	}

	public function testALengthSaidForABodyNotMadeIsKeptForAHeadRequestOnly(): void
	{
		$said = new Response()->withHeader('Content-Length', '2048');

		self::assertSame('2048', ResponseEmitter::prepare($said, self::request('HEAD'))->getHeaderLine('Content-Length'));
		self::assertSame('0', ResponseEmitter::prepare($said, self::request('GET'))->getHeaderLine('Content-Length'));
	}

	private static function request(string $method): Request
	{
		return new Request(
			$method,
			Uri::createFromString('http://localhost/page'),
			new Headers(),
			[],
			[],
			new RequestBody(),
		);
	}

	/**
	 * @return array{0: Response, 1: string} the prepared response, and the body it sends
	 */
	private static function send(string $method): array
	{
		$response = ResponseEmitter::prepare(
			new Response()
				->withHeader('Content-Type', 'text/plain')
				->withBody(Body::fromString('Hello World')),
			self::request($method)
		);

		return [$response, \implode('', \iterator_to_array(ResponseEmitter::bodyChunks($response), false))];
	}
}
