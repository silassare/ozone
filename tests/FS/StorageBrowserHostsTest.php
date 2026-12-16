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

namespace OZONE\Tests\FS;

use Override;
use OZONE\Core\App\Settings;
use OZONE\Core\FS\Drivers\AbstractLocalStorage;
use OZONE\Core\FS\Drivers\MinioStorage;
use OZONE\Core\FS\Drivers\PrivateLocalStorage;
use OZONE\Core\FS\FS;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class StorageBrowserHostsTest.
 *
 * The hosts a browser reaches a storage's files at, read from the configuration: no server is
 * called.
 *
 * @internal
 */
#[CoversClass(MinioStorage::class)]
#[CoversClass(AbstractLocalStorage::class)]
final class StorageBrowserHostsTest extends TestCase
{
	private const array KEYS = [
		'OZ_MINIO_BUCKETS',
		'OZ_MINIO_ENDPOINT',
		'OZ_MINIO_PUBLIC_ENDPOINT',
		'OZ_MINIO_ACCESS_KEY',
		'OZ_MINIO_SECRET_KEY',
	];

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		Settings::set('oz.files.minio', 'OZ_MINIO_BUCKETS', [FS::PRIVATE_STORAGE => ['bucket' => 'files']]);
		Settings::set('oz.files.minio', 'OZ_MINIO_ENDPOINT', 'http://minio:9000');
		Settings::set('oz.files.minio', 'OZ_MINIO_ACCESS_KEY', 'key');
		Settings::set('oz.files.minio', 'OZ_MINIO_SECRET_KEY', 'secret');
	}

	#[Override]
	protected function tearDown(): void
	{
		foreach (self::KEYS as $key) {
			Settings::unset('oz.files.minio', $key);
		}

		parent::tearDown();
	}

	public function testALocalStorageHandsABrowserNoHost(): void
	{
		self::assertSame([], PrivateLocalStorage::get(FS::PRIVATE_STORAGE)->browserHosts());
	}

	public function testAMinioStorageHandsItsOwnEndpointsHost(): void
	{
		self::assertSame(['minio:9000'], MinioStorage::get(FS::PRIVATE_STORAGE)->browserHosts());
	}

	/**
	 * The public endpoint is the one a browser is given, its port left out where it is the scheme's.
	 */
	public function testAMinioStorageHandsItsPublicEndpointsHost(): void
	{
		Settings::set('oz.files.minio', 'OZ_MINIO_PUBLIC_ENDPOINT', 'https://Files.Example.com:443');

		self::assertSame(['files.example.com'], MinioStorage::get(FS::PRIVATE_STORAGE)->browserHosts());
	}
}
