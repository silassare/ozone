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

namespace OZONE\Tests\App;

use OZONE\Core\App\Context;
use OZONE\Core\App\Settings;
use OZONE\Core\Exceptions\RuntimeException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A scope served at a path of its origin: what a link built with no request leading there carries,
 * a message's or a worker's, as a request served at that path already reads it off `SCRIPT_NAME`.
 *
 * @internal
 */
#[CoversClass(Context::class)]
final class ScopePathTest extends TestCase
{
	public function testALinkBuiltAtTheScopesOriginCarriesItsPath(): void
	{
		Settings::set('oz.request', 'OZ_DEFAULT_ORIGIN', 'https://example.com');
		Settings::set('oz.request', 'OZ_SCOPE_PATH', '/api/');

		try {
			$context = Context::atScopeOrigin();

			self::assertSame('/api', Context::scopePath());
			self::assertSame('https://example.com/api', $context->getBaseUrl());
			self::assertSame('https://example.com/api/qrcode/1', (string) $context->buildUri('/qrcode/1'));
		} finally {
			Settings::unset('oz.request', 'OZ_SCOPE_PATH');
			Settings::unset('oz.request', 'OZ_DEFAULT_ORIGIN');
		}
	}

	public function testAScopeAtItsOriginsRootBuildsItsLinksThere(): void
	{
		Settings::set('oz.request', 'OZ_DEFAULT_ORIGIN', 'https://example.com');

		try {
			self::assertSame('', Context::scopePath());
			self::assertSame('https://example.com/qrcode/1', (string) Context::atScopeOrigin()->buildUri('/qrcode/1'));
		} finally {
			Settings::unset('oz.request', 'OZ_DEFAULT_ORIGIN');
		}
	}

	public function testAPathThatIsNotPlainSegmentsIsRefused(): void
	{
		Settings::set('oz.request', 'OZ_SCOPE_PATH', '/api?x=1');

		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('oz.request.OZ_SCOPE_PATH is "api?x=1"');

			Context::scopePath();
		} finally {
			Settings::unset('oz.request', 'OZ_SCOPE_PATH');
		}
	}
}
