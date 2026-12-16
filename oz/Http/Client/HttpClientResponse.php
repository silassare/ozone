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

namespace OZONE\Core\Http\Client;

use Throwable;

/**
 * What a server answered a call {@see HttpClient} made: its status, its headers (names in lower
 * case, each with its values in order) and its body.
 */
final readonly class HttpClientResponse
{
	/**
	 * @param array<string, list<string>> $headers
	 */
	public function __construct(
		public int $status,
		public array $headers,
		public string $body,
	) {}

	/**
	 * The first value of a header, or null.
	 */
	public function header(string $name): ?string
	{
		return $this->headers[\strtolower($name)][0] ?? null;
	}

	/**
	 * Whether the status is 2xx.
	 */
	public function isSuccessful(): bool
	{
		return $this->status >= 200 && $this->status <= 299;
	}

	/**
	 * The body read as a JSON object or list, null when it is not one.
	 *
	 * @return null|array<array-key, mixed>
	 */
	public function json(): ?array
	{
		try {
			$json = \json_decode($this->body, true, 64, \JSON_THROW_ON_ERROR);
		} catch (Throwable) {
			return null;
		}

		return \is_array($json) ? $json : null;
	}
}
