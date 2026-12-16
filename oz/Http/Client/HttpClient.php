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

use OZONE\Core\App\Settings;
use OZONE\Core\Exceptions\RuntimeException;

/**
 * The client of the calls the server makes out: the one every feature calling another server goes
 * through, so the address guard ({@see AddressGuard}) is applied once, in one place.
 *
 * Each call, and each redirection it follows, resolves its host, refuses it unless every address is
 * public or allowed, and connects to one of those addresses -- never to the name again, so a name
 * cannot resolve elsewhere between the check and the call. TLS certificates are checked against the
 * host name. An answer is read up to a size limit, within a time limit.
 */
final readonly class HttpClient
{
	/**
	 * @param float        $timeout       the time limit of one exchange, in seconds
	 * @param int          $max_body      the largest answer read, in bytes
	 * @param int          $max_redirects how many redirections are followed, 0 for none (a 3xx is
	 *                                    then answered as it is)
	 * @param bool         $https_only    whether plain http is refused, except to a host the guard
	 *                                    allows by name or range
	 * @param AddressGuard $guard         what the addresses are judged by
	 */
	public function __construct(
		private float $timeout = 10.0,
		private int $max_body = 10485760,
		private int $max_redirects = 0,
		private bool $https_only = false,
		private AddressGuard $guard = new AddressGuard(),
	) {}

	/**
	 * A client with the project's limits and guard (`oz.http.client`).
	 */
	public static function fromSettings(int $max_redirects = 0, bool $https_only = false, ?float $timeout = null): self
	{
		return new self(
			$timeout ?? (float) Settings::get(AddressGuard::SETTINGS, 'OZ_HTTP_CLIENT_TIMEOUT', 10),
			(int) Settings::get(AddressGuard::SETTINGS, 'OZ_HTTP_CLIENT_MAX_BODY', 10485760),
			$max_redirects,
			$https_only,
			AddressGuard::fromSettings(),
		);
	}

	/**
	 * Sends a request.
	 *
	 * @param array<string, string> $headers
	 *
	 * @throws RuntimeException when the address is refused (`OZ_HTTP_CLIENT_ADDRESS_REFUSED`,
	 *                          `OZ_HTTP_CLIENT_URL_NOT_ALLOWED`, `OZ_HTTP_CLIENT_HOST_UNKNOWN`) or
	 *                          the exchange fails (`OZ_HTTP_CLIENT_FAILED`)
	 */
	public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpClientResponse
	{
		$method = \strtoupper($method);

		for ($hop = 0;; ++$hop) {
			$response = $this->exchange($method, $url, $headers, $body);
			$location = $response->header('location');

			if ($hop >= $this->max_redirects || null === $location || $response->status < 300 || $response->status > 399) {
				return $response;
			}

			$url = self::resolveLocation($url, $location);

			// A 303, and a 301 or 302 answering a POST, is followed by a GET without the body.
			if (303 === $response->status || ('POST' === $method && \in_array($response->status, [301, 302], true))) {
				$method = 'GET';
				$body   = null;

				unset($headers['Content-Type'], $headers['content-type']);
			}
		}
	}

	/**
	 * Refuses an address of another scheme, of no host, or plain http where only https is.
	 *
	 * @return array{scheme: string, host: string, port: int, target: string}
	 *
	 * @throws RuntimeException
	 */
	public function parse(string $url): array
	{
		$parts  = \parse_url($url) ?: [];
		$scheme = \strtolower($parts['scheme'] ?? '');
		$host   = \strtolower($parts['host'] ?? '');

		if ('' === $host || !\in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
			throw new RuntimeException('OZ_HTTP_CLIENT_URL_NOT_ALLOWED', ['_url' => $url]);
		}

		if ('http' === $scheme && $this->https_only && !$this->guard->allowsHost($host)) {
			throw new RuntimeException('OZ_HTTP_CLIENT_URL_NOT_ALLOWED', ['_url' => $url, '_reason' => 'https only']);
		}

		$target = ($parts['path'] ?? '') ?: '/';

		if (isset($parts['query'])) {
			$target .= '?' . $parts['query'];
		}

		return [
			'scheme' => $scheme,
			'host'   => $host,
			'port'   => $parts['port'] ?? ('https' === $scheme ? 443 : 80),
			'target' => $target,
		];
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function exchange(string $method, string $url, array $headers, ?string $body): HttpClientResponse
	{
		$parsed    = $this->parse($url);
		$addresses = $this->guard->addressesOf($parsed['host']);
		$default   = ('https' === $parsed['scheme'] ? 443 : 80) === $parsed['port'];
		$host_line = $parsed['host'] . ($default ? '' : ':' . $parsed['port']);
		$lines     = 'Host: ' . $host_line . "\r\n";

		foreach (['User-Agent' => 'OZone'] + $headers as $name => $value) {
			if ('host' !== \strtolower($name)) {
				$lines .= $name . ': ' . \str_replace(["\r", "\n"], '', $value) . "\r\n";
			}
		}

		$context = \stream_context_create([
			'http' => [
				'method'           => $method,
				'header'           => $lines,
				'content'          => $body ?? '',
				'follow_location'  => 0,
				'ignore_errors'    => true,
				'timeout'          => $this->timeout,
				'protocol_version' => 1.1,
			],
			'ssl'  => [
				'verify_peer'      => true,
				'verify_peer_name' => true,
				'peer_name'        => \trim($parsed['host'], '[]'),
			],
		]);

		$stream = false;
		$error  = 'no address';

		foreach ($addresses as $address) {
			$ip     = \str_contains($address, ':') ? '[' . $address . ']' : $address;
			$stream = @\fopen($parsed['scheme'] . '://' . $ip . ':' . $parsed['port'] . $parsed['target'], 'rb', false, $context);

			if (false !== $stream) {
				break;
			}

			$error = \error_get_last()['message'] ?? 'no answer';
		}

		if (false === $stream) {
			throw self::failed($url, 0, $error);
		}

		$content = (string) \stream_get_contents($stream, $this->max_body + 1);
		$meta    = \stream_get_meta_data($stream);

		\fclose($stream);

		if (\strlen($content) > $this->max_body) {
			throw self::failed($url, 0, 'answer larger than ' . $this->max_body . ' bytes');
		}

		$status  = 0;
		$headers = [];

		foreach ((array) ($meta['wrapper_data'] ?? []) as $line) {
			$line = (string) $line;

			if (1 === \preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m)) {
				$status  = (int) $m[1];
				$headers = [];
			} elseif (\str_contains($line, ':')) {
				[$name, $value]                        = \explode(':', $line, 2);
				$headers[\strtolower(\trim($name))][]  = \trim($value);
			}
		}

		return new HttpClientResponse($status, $headers, $content);
	}

	private static function resolveLocation(string $base, string $location): string
	{
		if (1 === \preg_match('~^[a-z][a-z0-9+.-]*://~i', $location)) {
			return $location;
		}

		$parts  = \parse_url($base) ?: [];
		$origin = ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');

		if (\str_starts_with($location, '//')) {
			return ($parts['scheme'] ?? 'http') . ':' . $location;
		}

		if (\str_starts_with($location, '/')) {
			return $origin . $location;
		}

		$path = $parts['path'] ?? '/';

		return $origin . \substr($path, 0, (int) \strrpos($path, '/') + 1) . $location;
	}

	private static function failed(string $url, int $status, string $reason): RuntimeException
	{
		return new RuntimeException('OZ_HTTP_CLIENT_FAILED', [
			'_url'    => $url,
			'_status' => $status,
			'_reason' => $reason,
		]);
	}
}
