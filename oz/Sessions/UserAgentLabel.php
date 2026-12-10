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

namespace OZONE\Core\Sessions;

/**
 * What a person recognizes a session by: the browser and the system a `User-Agent` names, as
 * words a list of sessions shows ("Firefox", "Linux"), never a version or a device model.
 *
 * The order is load-bearing: Edge and Opera say Chrome too, Chrome says Safari, and an Android
 * phone says Linux; the first that matches is the one named. What none matches is null, and a
 * list says "Unknown browser" rather than guessing.
 */
final class UserAgentLabel
{
	/** @var array<string, string> a pattern, and the browser it names */
	private const array BROWSERS = [
		'~\bEdg(?:e|A|iOS)?/~'        => 'Edge',
		'~\b(?:OPR|Opera)/~'          => 'Opera',
		'~\bSamsungBrowser/~'         => 'Samsung Internet',
		'~\b(?:Firefox|FxiOS)/~'      => 'Firefox',
		'~\b(?:Chrome|CriOS)/~'       => 'Chrome',
		'~\bVersion/[\d.]+.*Safari/~' => 'Safari',
	];

	/** @var array<string, string> a pattern, and the system it names */
	private const array SYSTEMS = [
		'~\bAndroid\b~'           => 'Android',
		'~\b(?:iPhone|iPad|iPod)~' => 'iOS',
		'~\bCrOS\b~'              => 'ChromeOS',
		'~\bWindows\b~'           => 'Windows',
		'~\bMac OS X\b~'          => 'macOS',
		'~\bLinux\b~'             => 'Linux',
	];

	/**
	 * @return array{browser: null|string, os: null|string}
	 */
	public static function of(?string $user_agent): array
	{
		if (null === $user_agent || '' === $user_agent) {
			return ['browser' => null, 'os' => null];
		}

		return [
			'browser' => self::first(self::BROWSERS, $user_agent),
			'os'      => self::first(self::SYSTEMS, $user_agent),
		];
	}

	/**
	 * @param array<string, string> $patterns
	 */
	private static function first(array $patterns, string $user_agent): ?string
	{
		foreach ($patterns as $pattern => $name) {
			if (1 === \preg_match($pattern, $user_agent)) {
				return $name;
			}
		}

		return null;
	}
}
