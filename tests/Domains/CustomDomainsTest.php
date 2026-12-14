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

namespace OZONE\Tests\Domains;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use OZONE\Core\Domains\CustomDomains;
use OZONE\Core\Domains\DomainProbe;
use OZONE\Core\Domains\Enums\CertificateHolder;
use OZONE\Core\Domains\Enums\CertificateState;
use OZONE\Core\Domains\Enums\DomainReach;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Class CustomDomainsTest.
 *
 * What deciding about an attached domain takes without a network or a database: what an answer to
 * the reach check says, where a redirection may lead, which certificate given by hand is taken, and
 * what a certificate waits for. Asking a real domain and serving one is
 * `Integration\Domains\CustomDomainsServedTest`.
 *
 * @internal
 */
#[CoversClass(CustomDomains::class)]
#[CoversClass(DomainProbe::class)]
final class CustomDomainsTest extends TestCase
{
	private const string TOKEN = 'a3f1c2d4e5b6a7980a1b2c3d4e5f60718293a4b5c6d7e8f90123456789abcdef';

	public function testOnlyTheTokenExpectedSaysTheDomainReaches(): void
	{
		self::assertNull(DomainProbe::verdict(200, self::TOKEN . "\n", self::TOKEN));

		$other = DomainProbe::verdict(200, \str_repeat('0', 64), self::TOKEN);

		self::assertNotNull($other);
		self::assertSame('OZ_DOMAIN_REACH_OTHER_TOKEN', $other->getText());

		$missing = DomainProbe::verdict(404, 'Not Found', self::TOKEN);

		self::assertNotNull($missing);
		self::assertSame('OZ_DOMAIN_REACH_NO_TOKEN', $missing->getText());
		self::assertSame(['status' => 404], $missing->getData());

		// The right token under an error status is a page that happens to show it, not an answer.
		self::assertNotNull(DomainProbe::verdict(500, self::TOKEN, self::TOKEN));
		// A prefix is not the token.
		self::assertNotNull(DomainProbe::verdict(200, \substr(self::TOKEN, 0, 32), self::TOKEN));
	}

	public function testARedirectionResolvesAgainstTheUrlThatAnsweredIt(): void
	{
		$from = 'http://shop.example.org/.well-known/oz-domain';

		self::assertSame(
			'https://shop.example.org/.well-known/oz-domain',
			DomainProbe::redirection($from, 'https://shop.example.org/.well-known/oz-domain')
		);
		self::assertSame('http://shop.example.org/other', DomainProbe::redirection($from, '/other'));
		self::assertSame('http://cdn.example.net/x', DomainProbe::redirection($from, '//cdn.example.net/x'));
		self::assertNull(DomainProbe::redirection($from, 'ftp://shop.example.org/'));
		self::assertNull(DomainProbe::redirection($from, 'javascript:alert(1)'));
	}

	#[DataProvider('provideACertificateWaitsForWhatItsHolderNeedsCases')]
	public function testACertificateWaitsForWhatItsHolderNeeds(
		CertificateHolder $holder,
		DomainReach $reach,
		bool $given,
		CertificateState $state
	): void {
		self::assertSame($state, CustomDomains::certStateFor($holder, $reach, $given));
	}

	public static function provideACertificateWaitsForWhatItsHolderNeedsCases(): iterable
	{
		return [
			'server, not asked yet'      => [CertificateHolder::SERVER, DomainReach::CHECKING, false, CertificateState::WAITING],
			'server, does not reach'     => [CertificateHolder::SERVER, DomainReach::UNREACHABLE, false, CertificateState::WAITING],
			'server, reaches'            => [CertificateHolder::SERVER, DomainReach::REACHES, false, CertificateState::PENDING],
			'hand, nothing given'        => [CertificateHolder::HAND, DomainReach::REACHES, false, CertificateState::WAITING],
			'hand, given'                => [CertificateHolder::HAND, DomainReach::UNREACHABLE, true, CertificateState::PENDING],
			'proxy, read once it reaches' => [CertificateHolder::PROXY, DomainReach::CHECKING, false, CertificateState::PENDING],
		];
	}

	public function testACertificateNamesTheHostByItsDnsNamesOrAWildcardOneLabelAbove(): void
	{
		$parsed = [
			'subject'    => ['CN' => 'ignored.example.org'],
			'extensions' => ['subjectAltName' => 'DNS:shop.example.org, DNS:*.boutique.example.net, IP Address:192.0.2.1'],
		];

		self::assertTrue(CustomDomains::certificateNames($parsed, 'shop.example.org'));
		self::assertTrue(CustomDomains::certificateNames($parsed, 'SHOP.example.org'));
		self::assertTrue(CustomDomains::certificateNames($parsed, 'www.boutique.example.net'));
		// A wildcard covers one label, never two, nor its own base.
		self::assertFalse(CustomDomains::certificateNames($parsed, 'a.b.boutique.example.net'));
		self::assertFalse(CustomDomains::certificateNames($parsed, 'boutique.example.net'));
		// The common name counts only where there are no DNS names.
		self::assertFalse(CustomDomains::certificateNames($parsed, 'ignored.example.org'));
		self::assertTrue(CustomDomains::certificateNames(['subject' => ['CN' => 'old.example.org']], 'old.example.org'));
	}

	public function testACertificateGivenByHandIsTakenWithItsOwnKeyAndForItsDomainOnly(): void
	{
		[$chain, $key] = self::selfSigned('shop.example.org', 30);
		[, $other_key] = self::selfSigned('shop.example.org', 30);

		$valid_to = CustomDomains::readCertificate('shop.example.org', $chain, $key);

		self::assertGreaterThan(\time() + 29 * 86400, $valid_to);
		self::assertLessThan(\time() + 31 * 86400, $valid_to);

		foreach (
			[
				'OZ_DOMAIN_CERT_KEY_MISMATCH' => ['shop.example.org', $chain, $other_key],
				'OZ_DOMAIN_CERT_OTHER_NAME'   => ['www.example.org', $chain, $key],
				'OZ_DOMAIN_CERT_UNREADABLE'   => ['shop.example.org', 'not a certificate', $key],
			] as $expected => [$host, $c, $k]
		) {
			try {
				CustomDomains::readCertificate($host, $c, $k);

				self::fail($expected . ' was expected.');
			} catch (InvalidArgumentException $e) {
				self::assertSame($expected, $e->getMessage());
			}
		}
	}

	public function testAnExpiredCertificateIsRefused(): void
	{
		[$chain, $key] = self::selfSigned('shop.example.org', 0);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('OZ_DOMAIN_CERT_EXPIRED');

		CustomDomains::readCertificate('shop.example.org', $chain, $key);
	}

	/**
	 * A certificate signed by its own key, made by OpenSSL, naming a host in its DNS names.
	 *
	 * @param int $days how long it is valid from now; 0 for one that has expired
	 *
	 * @return array{0: string, 1: string} the certificate and its key, in PEM
	 */
	private static function selfSigned(string $host, int $days): array
	{
		$config = \tempnam(\sys_get_temp_dir(), 'oz_cert_');

		self::assertIsString($config);

		\file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[ext]\nsubjectAltName = DNS:{$host}\n");

		try {
			$key = \openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

			self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);

			$options = ['config' => $config, 'x509_extensions' => 'ext', 'digest_alg' => 'sha256'];
			$csr     = \openssl_csr_new(['commonName' => $host], $key, $options);

			self::assertNotFalse($csr);
			self::assertNotTrue($csr);

			// No days at all: it ends the second it starts, which is past by the time it is read.
			$cert = \openssl_csr_sign($csr, null, $key, $days, $options);

			self::assertNotFalse($cert);
			self::assertTrue(\openssl_x509_export($cert, $chain));
			self::assertTrue(\openssl_pkey_export($key, $pem));

			return [$chain, $pem];
		} finally {
			\unlink($config);
		}
	}
}
