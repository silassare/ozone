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

namespace OZONE\Tests\App;

use Override;
use OZONE\Core\App\EnvSetting;
use OZONE\Core\App\InstanceLayout;
use OZONE\Core\App\Settings;
use OZONE\Core\OZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A setting read from the environment: resolved when its group is read, and written back as the
 * same call when another key of the group is set, rather than as the value it read.
 *
 * @internal
 */
#[CoversClass(EnvSetting::class)]
#[CoversClass(Settings::class)]
final class EnvSettingTest extends TestCase
{
	private const string GROUP = 'oztest.env';

	private const string VAR = 'OZTEST_ENV_SETTING_ORIGIN';

	#[Override]
	protected function tearDown(): void
	{
		Settings::useBundles(null);

		$file = self::statefulFile();

		if (\is_file($file)) {
			\unlink($file);
		}

		parent::tearDown();
	}

	public function testItIsReadFromTheEnvironmentAndFallsBackToItsDefault(): void
	{
		self::write("<?php return ['ORIGIN' => env_setting('OZTEST_ENV_SETTING_NOT_SET', 'http://localhost')];");

		self::assertSame('http://localhost', Settings::get(self::GROUP, 'ORIGIN', null, true));

		OZone::env()->upset(self::VAR, 'http://web.kora.localhost:5300');
		self::write("<?php return ['ORIGIN' => env_setting('" . self::VAR . "', 'http://localhost')];");

		self::assertSame('http://web.kora.localhost:5300', Settings::get(self::GROUP, 'ORIGIN', null, true));
		self::assertSame(['ORIGIN' => 'http://web.kora.localhost:5300'], Settings::load(self::GROUP, true));
	}

	public function testSettingAnotherKeyWritesTheCallBackAndNotTheValue(): void
	{
		OZone::env()->upset(self::VAR, 'http://web.kora.localhost:5300');
		self::write("<?php return ['ORIGIN' => env_setting('" . self::VAR . "', 'http://localhost')];");

		Settings::load(self::GROUP, true);
		Settings::set(self::GROUP, 'PATH', '/api');

		$written = (string) \file_get_contents(self::statefulFile());

		self::assertStringContainsString("env_setting('" . self::VAR . "', 'http://localhost')", $written);
		self::assertStringNotContainsString('web.kora.localhost', $written);
		self::assertSame('http://web.kora.localhost:5300', Settings::get(self::GROUP, 'ORIGIN', null, true));
	}

	public function testABundleKeepsItAsAnEnvironmentSetting(): void
	{
		$dir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'oz_env_setting_' . \bin2hex(\random_bytes(6));

		\mkdir($dir, 0o775, true);
		\file_put_contents(
			$dir . \DIRECTORY_SEPARATOR . 'oztest.envbundle.php',
			"<?php return ['ORIGIN' => env_setting('OZTEST_ENV_SETTING_NOT_SET', 'http://bundled')];",
		);

		try {
			Settings::addSource($dir);
			Settings::useBundles(true);

			self::assertSame('http://bundled', Settings::get('oztest.envbundle', 'ORIGIN', null, true));

			$bundles = \glob(
				InstanceLayout::releaseBuildPath(app()->getProjectDir()->getRoot(), InstanceLayout::BUILD_SETTINGS)
				. \DIRECTORY_SEPARATOR . \hash('xxh128', $dir) . '.*.php'
			) ?: [];

			self::assertCount(1, $bundles);
			self::assertStringContainsString('EnvSetting::__set_state', (string) \file_get_contents($bundles[0]));
		} finally {
			\unlink($dir . \DIRECTORY_SEPARATOR . 'oztest.envbundle.php');
			\rmdir($dir);
		}
	}

	private static function write(string $code): void
	{
		\file_put_contents(self::statefulFile(), $code);
	}

	private static function statefulFile(): string
	{
		return app()->getStatefulSettingsDir()->getRoot() . \DIRECTORY_SEPARATOR . self::GROUP . '.php';
	}
}
