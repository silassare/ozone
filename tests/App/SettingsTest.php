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

use OZONE\Core\App\Settings;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\OZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(Settings::class)]
final class SettingsTest extends TestCase
{
	/**
	 * Two edits of a group of another scope than the one in use, in a row: the second starts from
	 * what the first wrote. It started from the group as that scope had read it before both, so the
	 * first edit was lost -- the reload after a write is the current scope's, not the edited one's.
	 */
	public function testASecondEditOfAnotherScopesGroupKeepsTheFirst(): void
	{
		// A scope of the project is a directory of its `scopes/`.
		$home = app()->getProjectDir()->getRoot() . 'scopes' . \DIRECTORY_SEPARATOR . 'oztest-other';
		$dir  = $home . \DIRECTORY_SEPARATOR . 'settings';

		\mkdir($dir, 0o775, true);

		$scope = scope('oztest-other');
		$file  = $dir . \DIRECTORY_SEPARATOR . 'oz.request.php';

		try {
			\file_put_contents($file, "<?php return ['OZ_DEFAULT_ORIGIN' => 'http://localhost'];");

			// Read once in that scope, as a command reading a scope's origin before editing it does.
			self::assertSame(
				'http://localhost',
				OZone::inScope($scope, static fn (): mixed => Settings::get('oz.request', 'OZ_DEFAULT_ORIGIN'), true),
			);

			// As `oz oweb init` does to the API scope: its path, then its origin.
			Settings::set('oz.request', 'OZ_SCOPE_PATH', '/api', $scope, false);
			Settings::set('oz.request', 'OZ_DEFAULT_ORIGIN', 'http://web.localhost', $scope, false);

			self::assertSame(
				['OZ_DEFAULT_ORIGIN' => 'http://web.localhost', 'OZ_SCOPE_PATH' => '/api'],
				require $file,
			);
		} finally {
			@\unlink($file);
			@\rmdir($dir);
			@\rmdir($home);
		}
	}

	/**
	 * A group file this process never read -- written by another, as `oz scopes add` writes a new
	 * scope's -- is edited from what it holds, and not from nothing.
	 */
	public function testAnEditOfAFileThisProcessNeverReadKeepsWhatItHolds(): void
	{
		$home = app()->getProjectDir()->getRoot() . 'scopes' . \DIRECTORY_SEPARATOR . 'oztest-unread';
		$dir  = $home . \DIRECTORY_SEPARATOR . 'settings';
		$file = $dir . \DIRECTORY_SEPARATOR . 'oz.request.php';

		\mkdir($dir, 0o775, true);

		try {
			$scope = scope('oztest-unread');

			\file_put_contents($file, "<?php return ['OZ_DEFAULT_ORIGIN' => 'http://localhost', 'OZ_SCOPE_PATH' => '/shop'];");

			Settings::set('oz.request', 'OZ_DEFAULT_ORIGIN', 'http://web.localhost', $scope, false);

			self::assertSame(
				['OZ_DEFAULT_ORIGIN' => 'http://web.localhost', 'OZ_SCOPE_PATH' => '/shop'],
				require $file,
			);
		} finally {
			@\unlink($file);
			@\rmdir($dir);
			@\rmdir($home);
		}
	}

	/**
	 * A group naming what runs is never edited by the application (its stateful directory), and is
	 * by a developer scaffolding the project's source from the console.
	 */
	public function testAGroupClosedToRuntimeEditsIsOpenToTheSource(): void
	{
		$file = app()->getSettingsDir()->getRoot() . \DIRECTORY_SEPARATOR . 'oz.programs.php';
		$kept = \is_file($file) ? (string) \file_get_contents($file) : null;

		try {
			Settings::set('oz.programs', 'OZ_PROGRAMS_TIMEOUT', 90, null, false);

			self::assertSame(90, (require $file)['OZ_PROGRAMS_TIMEOUT'] ?? null);

			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('Runtime settings edit is disabled for "oz.programs"');

			Settings::set('oz.programs', 'OZ_PROGRAMS_TIMEOUT', 120);
		} finally {
			// Undone through the settings too, so what this process holds is the group as it was.
			Settings::unset('oz.programs', 'OZ_PROGRAMS_TIMEOUT', null, false);
			null === $kept ? @\unlink($file) : \file_put_contents($file, $kept);
			Settings::load('oz.programs', true);
		}
	}

	public function testEveryStatefulEditMovesTheDirectoryMtime(): void
	{
		$root = app()->getStatefulSettingsDir()->getRoot();

		try {
			$mtimes = [self::mtime($root)];

			// Within one second: the mtime is read in seconds, and route tables are keyed by it.
			Settings::set('oz.gc', 'OZ_GC_PROBABILITY', 3);
			$mtimes[] = self::mtime($root);

			Settings::set('oz.gc', 'OZ_GC_PROBABILITY', 4);
			$mtimes[] = self::mtime($root);

			self::assertGreaterThan($mtimes[0], $mtimes[1]);
			self::assertGreaterThan($mtimes[1], $mtimes[2]);
		} finally {
			Settings::unset('oz.gc', 'OZ_GC_PROBABILITY');
		}
	}

	private static function mtime(string $dir): int
	{
		\clearstatcache(true, $dir);

		return (int) \filemtime($dir);
	}
}
