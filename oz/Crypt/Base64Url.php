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

namespace OZONE\Core\Crypt;

/**
 * Base64 with the URL and file name safe alphabet, without padding (RFC 4648, section 5), as JSON web
 * tokens, WebAuthn and signed links write bytes.
 */
final class Base64Url
{
	public static function encode(string $bytes): string
	{
		return \rtrim(\strtr(\base64_encode($bytes), '+/', '-_'), '=');
	}

	/**
	 * The bytes a text holds, or null when it is not base64url.
	 */
	public static function decode(string $text): ?string
	{
		if (1 !== \preg_match('~^[A-Za-z0-9_-]*$~', $text)) {
			return null;
		}

		$bytes = \base64_decode(\strtr($text, '-_', '+/'), true);

		return false === $bytes ? null : $bytes;
	}
}
