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

namespace OZONE\Core\Domains;

use OZONE\Core\Lang\I18nMessage;

/**
 * Class DomainProbe.
 *
 * Asks a domain itself whether it leads to the project, and reads the certificate it shows.
 *
 * The domain is asked, never its DNS: a proxy or a CDN in front shows its own addresses, and only
 * the answer at `{domain}/.well-known/oz-domain` says where a request for it ends up. That answer
 * carrying the token the project serves for the domain proves both that it leads here and that
 * whoever points it controls it.
 */
final readonly class DomainProbe
{
	/** How many redirections are followed, each to the same host: http to https, a trailing slash. */
	public const int MAX_REDIRECTS = 3;

	/** The most of an answer read: a token is 64 characters. */
	private const int MAX_BODY = 1024;

	/**
	 * @param float $timeout seconds one request may take, connecting included
	 */
	public function __construct(private float $timeout = 10.0) {}

	/**
	 * Asks the domain for its token: null when it answered with the one expected, else why not.
	 *
	 * @param string $host     the domain, lowercase
	 * @param string $expected the token this project serves for it
	 */
	public function reach(string $host, string $expected): ?I18nMessage
	{
		$url = 'http://' . $host . CustomDomains::WELL_KNOWN_PATH;

		for ($hop = 0; $hop <= self::MAX_REDIRECTS; ++$hop) {
			$answer = $this->get($url);

			if (null === $answer['status']) {
				return new I18nMessage('OZ_DOMAIN_REACH_NO_ANSWER', ['error' => $answer['error']]);
			}

			$location = $answer['location'];

			if ($answer['status'] >= 300 && $answer['status'] < 400 && null !== $location) {
				$next = self::redirection($url, $location);

				if (null === $next || \strtolower((string) \parse_url($next, \PHP_URL_HOST)) !== $host) {
					return new I18nMessage('OZ_DOMAIN_REACH_REDIRECTED', ['location' => $location]);
				}

				$url = $next;

				continue;
			}

			return self::verdict($answer['status'], $answer['body'], $expected);
		}

		return new I18nMessage('OZ_DOMAIN_REACH_REDIRECTED', ['location' => $url]);
	}

	/**
	 * What an answer says: null when it carries the token expected, else why it does not.
	 *
	 * A pure function of the answer, so every case is asserted without a network.
	 */
	public static function verdict(int $status, string $body, string $expected): ?I18nMessage
	{
		$token = \trim($body);

		if (200 === $status && \hash_equals($expected, $token)) {
			return null;
		}

		if (200 === $status && 1 === \preg_match('~^[a-f0-9]{64}$~D', $token)) {
			// A token, not ours: the domain leads to another project, or another server of OZone.
			return new I18nMessage('OZ_DOMAIN_REACH_OTHER_TOKEN');
		}

		return new I18nMessage('OZ_DOMAIN_REACH_NO_TOKEN', ['status' => $status]);
	}

	/**
	 * Reads the certificate the domain shows over TLS, checked as a browser checks it (the chain
	 * against the system's authorities, the name against the host): its expiry as a timestamp, or
	 * why it was refused.
	 *
	 * @return array{valid_to: null|int, why: null|I18nMessage}
	 */
	public function certificate(string $host): array
	{
		$context = \stream_context_create(['ssl' => [
			'capture_peer_cert' => true,
			'verify_peer'       => true,
			'verify_peer_name'  => true,
			'peer_name'         => $host,
			'SNI_enabled'       => true,
		]]);

		$errno  = 0;
		$errstr = '';
		$socket = @\stream_socket_client(
			'ssl://' . $host . ':443',
			$errno,
			$errstr,
			$this->timeout,
			\STREAM_CLIENT_CONNECT,
			$context
		);

		if (false === $socket) {
			$error = \error_get_last()['message'] ?? $errstr;

			return ['valid_to' => null, 'why' => new I18nMessage('OZ_DOMAIN_CERT_REFUSED', [
				'error' => self::shorten('' !== $error ? $error : (string) $errno),
			])];
		}

		$params = \stream_context_get_params($socket);

		\fclose($socket);

		$cert   = $params['options']['ssl']['peer_certificate'] ?? null;
		$parsed = \is_object($cert) ? \openssl_x509_parse($cert) : false;

		if (false === $parsed || !isset($parsed['validTo_time_t'])) {
			return ['valid_to' => null, 'why' => new I18nMessage('OZ_DOMAIN_CERT_REFUSED', ['error' => 'unreadable'])];
		}

		return ['valid_to' => (int) $parsed['validTo_time_t'], 'why' => null];
	}

	/**
	 * Resolves where a redirection sends to, against the URL that answered it: null when it is not
	 * an http(s) URL.
	 */
	public static function redirection(string $from, string $location): ?string
	{
		if (\str_starts_with($location, '//')) {
			$location = (string) \parse_url($from, \PHP_URL_SCHEME) . ':' . $location;
		} elseif (\str_starts_with($location, '/')) {
			$location = (string) \parse_url($from, \PHP_URL_SCHEME) . '://' . (string) \parse_url($from, \PHP_URL_HOST)
				. $location;
		}

		$scheme = \strtolower((string) \parse_url($location, \PHP_URL_SCHEME));

		return ('http' === $scheme || 'https' === $scheme) ? $location : null;
	}

	/**
	 * One GET, redirections left to the caller.
	 *
	 * @return array{status: null|int, body: string, location: null|string, error: string}
	 */
	private function get(string $url): array
	{
		$context = \stream_context_create([
			'http' => [
				'method'          => 'GET',
				'follow_location' => 0,
				'ignore_errors'   => true,
				'timeout'         => $this->timeout,
				'header'          => "Accept: text/plain\r\nUser-Agent: OZone-domain-check\r\n",
			],
			'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
		]);

		$stream = @\fopen($url, 'r', false, $context);

		if (false === $stream) {
			$error = \error_get_last()['message'] ?? 'no answer';

			return ['status' => null, 'body' => '', 'location' => null, 'error' => self::shorten($error)];
		}

		$body = (string) \stream_get_contents($stream, self::MAX_BODY);
		$meta = \stream_get_meta_data($stream);

		\fclose($stream);

		$status   = null;
		$location = null;

		foreach ((array) ($meta['wrapper_data'] ?? []) as $line) {
			$line = (string) $line;

			if (1 === \preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m)) {
				$status   = (int) $m[1];
				$location = null;
			} elseif (1 === \preg_match('~^Location:\s*(\S+)~i', $line, $m)) {
				$location = $m[1];
			}
		}

		return ['status' => $status, 'body' => $body, 'location' => $location, 'error' => 'no status line'];
	}

	/**
	 * An error as PHP words it, without the function name it starts with, cut to fit a column.
	 */
	private static function shorten(string $error): string
	{
		$error = (string) \preg_replace('~^[a-z_]+\([^)]*\):\s*~i', '', $error);

		return \mb_substr($error, 0, 160);
	}
}
