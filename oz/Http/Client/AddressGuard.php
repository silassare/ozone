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
use OZONE\Core\Http\IpRange;

/**
 * Which addresses a call the server makes may reach: the public internet, and none of the
 * addresses that lead back into the machine or its network -- loopback, private, carrier-grade
 * NAT, link-local, unique local (ULA), multicast, reserved, documentation -- unless the project
 * allows one by name or by range (`OZ_HTTP_CLIENT_ALLOWED_PRIVATE`).
 *
 * A host name is judged by every address it resolves to, A and AAAA, and the call then goes to one
 * of those addresses: a name that resolved to a public address when checked cannot lead elsewhere
 * when connected. An address written another way (`2130706433`, `0x7f.1`, `[::ffff:127.0.0.1]`) is
 * resolved to the address it stands for, and judged as that. An IPv6 address carrying an IPv4 one
 * (mapped, NAT64, 6to4) is judged by the IPv4 address too.
 */
final class AddressGuard
{
	public const string SETTINGS = 'oz.http.client';

	/**
	 * The ranges refused, by what they are: the one list, for every caller that judges an address
	 * (a client of its own, a program given it).
	 */
	public const array REFUSED_RANGES = [
		'unspecified'   => ['0.0.0.0/8', '::/128'],
		'loopback'      => ['127.0.0.0/8', '::1/128'],
		'private'       => ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'],
		'shared'        => ['100.64.0.0/10'],
		'link-local'    => ['169.254.0.0/16', 'fe80::/10'],
		'unique-local'  => ['fc00::/7', 'fec0::/10'],
		'multicast'     => ['224.0.0.0/4', 'ff00::/8'],
		'reserved'      => ['192.0.0.0/24', '198.18.0.0/15', '240.0.0.0/4', '100::/64'],
		'documentation' => ['192.0.2.0/24', '198.51.100.0/24', '203.0.113.0/24', '2001:db8::/32'],
	];

	/**
	 * IPv6 ranges carrying an IPv4 address, and where it starts in the 16 bytes.
	 */
	private const array EMBEDDED_V4 = [
		'::ffff:0:0/96' => 12,
		'::/96'         => 12,
		'64:ff9b::/96'  => 12,
		'2002::/16'     => 2,
	];

	/**
	 * @param list<string> $allowed host names and IP ranges allowed though they are refused above
	 */
	public function __construct(private readonly array $allowed = []) {}

	/**
	 * The guard of the project's settings.
	 */
	public static function fromSettings(): self
	{
		$allowed = [];

		foreach ((array) Settings::get(self::SETTINGS, 'OZ_HTTP_CLIENT_ALLOWED_PRIVATE', []) as $entry) {
			if (\is_string($entry) && '' !== $entry) {
				$allowed[] = \strtolower($entry);
			}
		}

		return new self($allowed);
	}

	/**
	 * What an IP address is when it is refused (a key of {@see self::REFUSED_RANGES}), null when it
	 * is public. Not an address at all is refused as `invalid`.
	 */
	public static function refusedAs(string $ip): ?string
	{
		$packed = IpRange::pack($ip);

		if (null === $packed) {
			return 'invalid';
		}

		if (16 === \strlen($packed)) {
			foreach (self::EMBEDDED_V4 as $range => $offset) {
				if (IpRange::containsPacked($range, $packed)) {
					$v4 = (string) \inet_ntop(\substr($packed, $offset, 4));

					// `::/96` holds `::` and `::1` too, which are refused as themselves below.
					if ('::/96' !== $range || '0.0.0.0' !== $v4 && '0.0.0.1' !== $v4) {
						$why = self::refusedAs($v4);

						if (null !== $why) {
							return $why;
						}
					}
				}
			}
		}

		foreach (self::REFUSED_RANGES as $why => $ranges) {
			foreach ($ranges as $range) {
				if (IpRange::containsPacked($range, $packed)) {
					return $why;
				}
			}
		}

		return null;
	}

	/**
	 * The addresses a host may be reached at: every one it resolves to, each public or allowed.
	 *
	 * @return list<string> at least one
	 *
	 * @throws RuntimeException when it resolves to nothing, or to an address refused
	 */
	public function addressesOf(string $host): array
	{
		$host = \strtolower(\trim($host, '[]'));

		$addresses = null !== IpRange::pack($host) ? [$host] : self::resolve($host);

		if ([] === $addresses) {
			throw new RuntimeException('OZ_HTTP_CLIENT_HOST_UNKNOWN', ['_host' => $host]);
		}

		if (\in_array($host, $this->allowed, true)) {
			return $addresses;
		}

		foreach ($addresses as $address) {
			$why = self::refusedAs($address);

			if (null !== $why && !$this->allows($address)) {
				throw new RuntimeException('OZ_HTTP_CLIENT_ADDRESS_REFUSED', [
					'_host'    => $host,
					'_address' => $address,
					'_reason'  => $why,
				]);
			}
		}

		return $addresses;
	}

	/**
	 * Whether a host is allowed by name, or is an address in an allowed range.
	 */
	public function allowsHost(string $host): bool
	{
		$host = \strtolower(\trim($host, '[]'));

		return \in_array($host, $this->allowed, true) || (null !== IpRange::pack($host) && $this->allows($host));
	}

	private function allows(string $address): bool
	{
		foreach ($this->allowed as $entry) {
			if (IpRange::isValid($entry) && IpRange::contains($entry, $address)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Every address of a name: the system's resolver (the hosts file, and the forms `inet_aton`
	 * reads), then DNS for A and AAAA records.
	 *
	 * @return list<string>
	 */
	private static function resolve(string $host): array
	{
		if ('' === $host) {
			return [];
		}

		$found = \gethostbynamel($host) ?: [];

		$records = @\dns_get_record($host, \DNS_A | \DNS_AAAA) ?: [];

		foreach ($records as $record) {
			$ip = $record['ip'] ?? $record['ipv6'] ?? null;

			if (\is_string($ip)) {
				$found[] = $ip;
			}
		}

		return \array_values(\array_unique($found));
	}
}
