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

namespace OZONE\Tests\Cli\Deploy;

use OZONE\Core\Cli\Deploy\DeployInstaller;
use OZONE\Core\Cli\Server\Enums\PackageManager;
use OZONE\Core\Cli\Server\LocalHost;
use OZONE\Core\Exceptions\RuntimeException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class DeployInstallerTest.
 *
 * Installs into a directory standing for a server's `/`, on this machine: what is written, what is
 * said unchanged, what would be reloaded, and a web server's refused configuration put back.
 *
 * @internal
 */
#[CoversClass(DeployInstaller::class)]
final class DeployInstallerTest extends TestCase
{
	private string $dir;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		$this->dir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'oz_install_' . \bin2hex(\random_bytes(6));

		\mkdir($this->dir . '/deploy/logrotate', 0o775, true);
		\mkdir($this->dir . '/root', 0o775, true);
		\file_put_contents($this->dir . '/deploy/logrotate/shop', "/srv/shop/*.log {\n}\n");
	}

	#[Override]
	protected function tearDown(): void
	{
		new LocalHost()->run(\sprintf('rm -rf %s', \escapeshellarg($this->dir)));

		parent::tearDown();
	}

	public function testEachFileGoesWhereItsLayoutReadsIt(): void
	{
		$this->give('nginx/shop.test.conf', 'server {}');
		$this->give('php-fpm/shop-www.conf', '[shop-www]');
		$this->give('php/shop-preload.ini', 'opcache.preload = x');
		$this->give('systemd/shop-cron.timer', '[Timer]');

		$targets = static fn (PackageManager $manager, string $source): array => \array_column(
			new DeployInstaller($manager, $source)->files(),
			'link',
			'target'
		);
		$series = \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION;

		self::assertSame([
			'/etc/nginx/sites-available/shop.test.conf'          => '/etc/nginx/sites-enabled/shop.test.conf',
			'/etc/php/' . $series . '/fpm/pool.d/shop-www.conf'   => null,
			'/etc/php/' . $series . '/fpm/conf.d/99-shop-preload.ini' => null,
			'/etc/systemd/system/shop-cron.timer'                 => null,
			'/etc/logrotate.d/shop'                               => null,
		], $targets(PackageManager::APT, $this->dir . '/deploy'));

		self::assertArrayHasKey('/etc/nginx/http.d/shop.test.conf', $targets(PackageManager::APK, $this->dir . '/deploy'));
	}

	public function testALayoutNotKnownIsRefused(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('~by hand~');

		new DeployInstaller(PackageManager::DNF, $this->dir . '/deploy');
	}

	/**
	 * A second run changes nothing and says so; a file edited since is written again.
	 */
	public function testAFileIsWrittenOnlyWhereItDiffers(): void
	{
		$host      = new LocalHost();
		$installer = new DeployInstaller(PackageManager::APT, $this->dir . '/deploy', $this->dir . '/root');
		$target    = $this->dir . '/root/etc/logrotate.d/shop';

		$first = $installer->install($host);

		self::assertSame('written', $first['files'][0]['state']);
		self::assertSame(1, $first['changed']);
		self::assertSame([], $first['reloads'], 'logrotate has nothing to reload');
		self::assertNull($first['failed']);
		self::assertStringEqualsFile($target, "/srv/shop/*.log {\n}\n");

		$second = $installer->install($host);

		self::assertSame('unchanged', $second['files'][0]['state']);
		self::assertSame(0, $second['changed']);
		self::assertNull($second['files'][0]['diff']);

		\file_put_contents($target, "edited on the server\n");

		self::assertSame('written', $installer->install($host)['files'][0]['state']);
		self::assertStringEqualsFile($target, "/srv/shop/*.log {\n}\n");
	}

	/**
	 * A dry run shows the diff and what would be reloaded, and writes nothing.
	 */
	public function testADryRunShowsTheDiffsAndTheReloadsAndWritesNothing(): void
	{
		$this->give('nginx/shop.test.conf', "server {\n}\n");
		$this->give('systemd/shop-cron.timer', "[Timer]\n");
		$this->give('systemd/shop-cron.service', "[Service]\n");
		$this->give('systemd/shop-worker@.service', "[Service]\n");

		$answer = new DeployInstaller(PackageManager::APT, $this->dir . '/deploy', $this->dir . '/root')
			->install(new LocalHost(), true);

		self::assertSame(['would-write'], \array_values(\array_unique(\array_column($answer['files'], 'state'))));
		self::assertSame(5, $answer['changed']);
		self::assertStringContainsString("+server {\n", (string) $answer['files'][0]['diff']);
		self::assertSame([
			'systemctl daemon-reload',
			"systemctl enable --now 'shop-cron.timer'",
			"systemctl try-restart 'shop-worker@*.service'",
			'nginx -t',
			'systemctl reload nginx',
		], \array_column($answer['reloads'], 'command'), 'a service its timer starts is not started apart');
		self::assertDirectoryDoesNotExist($this->dir . '/root/etc');
	}

	/**
	 * A configuration its web server refuses is put back as it was, and fails the install: the
	 * next reload or reboot would load it otherwise.
	 */
	public function testARefusedWebServerConfigurationIsPutBack(): void
	{
		$host = new LocalHost();

		if ($host->hasBinary('nginx')) {
			self::markTestSkipped('An nginx is installed here, and would check its own configuration instead.');
		}

		$this->give('nginx/shop.test.conf', "server {\n}\n");

		$answer = new DeployInstaller(PackageManager::APT, $this->dir . '/deploy', $this->dir . '/root')->install($host);

		self::assertSame('nginx', $answer['failed']['kind'] ?? null);
		self::assertSame('nginx -t', $answer['failed']['command'] ?? null);
		self::assertFileDoesNotExist($this->dir . '/root/etc/nginx/sites-available/shop.test.conf');
		self::assertFalse(\is_link($this->dir . '/root/etc/nginx/sites-enabled/shop.test.conf'));
		// What needs no check stays installed.
		self::assertFileExists($this->dir . '/root/etc/logrotate.d/shop');
	}

	private function give(string $path, string $content): void
	{
		$file = $this->dir . '/deploy/' . $path;

		@\mkdir(\dirname($file), 0o775, true);
		\file_put_contents($file, $content);
	}
}
