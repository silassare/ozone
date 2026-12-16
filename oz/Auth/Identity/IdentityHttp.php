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

namespace OZONE\Core\Auth\Identity;

use OZONE\Core\App\Settings;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Http\Client\AddressGuard;
use OZONE\Core\Http\Client\HttpClient;
use OZONE\Core\Http\Client\HttpClientResponse;
use Throwable;

/**
 * The calls a server makes to an identity provider: its discovery document, its keys, its token
 * endpoint, its user information. JSON in and out, through {@see HttpClient} and its address guard,
 * over https only, within a time limit and a size limit, following no redirection.
 *
 * A provider on this machine or its network (one run for tests or development) is called only when
 * the project allows its host (`OZ_HTTP_CLIENT_ALLOWED_PRIVATE`), and then over plain http too.
 * A refusal or a failure of the client is answered as the provider's: its address not allowed
 * (`OZ_IDENTITY_PROVIDER_URL_NOT_ALLOWED`), or unreachable (`OZ_IDENTITY_PROVIDER_UNREACHABLE`).
 */
final readonly class IdentityHttp
{
	/** The largest answer read, in bytes: a key set or a discovery document is a few kilobytes. */
	public const int MAX_BODY = 1048576;

	public function __construct(private HttpClient $client = new HttpClient(10.0, self::MAX_BODY, 0, true)) {}

	/**
	 * A client with the time limit of `OZ_IDENTITY_HTTP_TIMEOUT` and the project's address guard.
	 */
	public static function fromSettings(): self
	{
		return new self(new HttpClient(
			(float) Settings::get('oz.auth.identity', 'OZ_IDENTITY_HTTP_TIMEOUT', 10),
			self::MAX_BODY,
			0,
			true,
			AddressGuard::fromSettings()
		));
	}

	/**
	 * Refuses an address that is not https, or plain http to a host the project does not allow.
	 */
	public function assertAllowedUrl(string $url): void
	{
		try {
			$this->client->parse($url);
		} catch (RuntimeException $e) {
			throw new RuntimeException('OZ_IDENTITY_PROVIDER_URL_NOT_ALLOWED', ['_url' => $url], $e);
		}
	}

	/**
	 * GETs a JSON object; anything but a 2xx answer holding one is a failure.
	 *
	 * @param array<string, string> $headers
	 *
	 * @return array<array-key, mixed>
	 */
	public function getJson(string $url, array $headers = []): array
	{
		$response = $this->send('GET', $url, null, $headers);
		$json     = $response->json();

		if (!$response->isSuccessful() || null === $json) {
			throw self::failed($url, $response->status);
		}

		return $json;
	}

	/**
	 * POSTs a form and reads the JSON object answered. A 4xx answer holding one is returned too, as a
	 * token endpoint says what it refused in one (RFC 6749, section 5.2).
	 *
	 * @param array<string, string> $fields
	 * @param array<string, string> $headers
	 *
	 * @return array<array-key, mixed>
	 */
	public function postForm(string $url, array $fields, array $headers = []): array
	{
		$response = $this->send('POST', $url, \http_build_query($fields, '', '&', \PHP_QUERY_RFC1738), [
			'Content-Type' => 'application/x-www-form-urlencoded',
		] + $headers);
		$json     = $response->json();

		if ($response->status < 200 || $response->status > 499 || null === $json) {
			throw self::failed($url, $response->status);
		}

		return $json;
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function send(string $method, string $url, ?string $body, array $headers): HttpClientResponse
	{
		$this->assertAllowedUrl($url);

		try {
			return $this->client->request($method, $url, ['Accept' => 'application/json'] + $headers, $body);
		} catch (RuntimeException $e) {
			if ('OZ_HTTP_CLIENT_ADDRESS_REFUSED' === $e->getMessage()) {
				throw new RuntimeException('OZ_IDENTITY_PROVIDER_URL_NOT_ALLOWED', ['_url' => $url], $e);
			}

			throw self::failed($url, 0, $e->getMessage(), $e);
		}
	}

	private static function failed(string $url, int $status, ?string $reason = null, ?Throwable $previous = null): RuntimeException
	{
		return new RuntimeException('OZ_IDENTITY_PROVIDER_UNREACHABLE', [
			'_url'    => $url,
			'_status' => $status,
			'_reason' => $reason,
		], $previous);
	}
}
