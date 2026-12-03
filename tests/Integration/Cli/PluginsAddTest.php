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

namespace OZONE\Tests\Integration\Cli;

use Override;
use OZONE\Core\Testing\OZTestProject;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * `oz plugins add`: a package's plugin enabled from what its ozone.json declares, and its
 * after-create step run in the project, given what follows `--`.
 *
 * The package is `fixtures/after-create-plugin`, installed from a path repository when the project is
 * made, as a project installs a package it requires; the step it declares writes down what it was
 * given.
 *
 * @internal
 */
#[CoversNothing]
final class PluginsAddTest extends TestCase
{
	private const string PACKAGE = 'oz-test/after-create';

	private const string PLUGIN = 'OZTest\\AfterCreate\\AfterCreatePlugin';

	private static ?OZTestProject $proj = null;

	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		$proj = OZTestProject::create(
			'plugins-add',
			deps: [self::PACKAGE => '@dev'],
			shared: false,
			fresh: true,
			repositories: [__DIR__ . '/fixtures/after-create-plugin'],
		);
		$proj->writeEnv([
			'OZ_DB_RDBMS' => 'sqlite',
			'OZ_DB_HOST'  => $proj->getPath() . '/plugins_add_test.sqlite',
		]);

		self::$proj = $proj;
	}

	#[Override]
	public static function tearDownAfterClass(): void
	{
		self::$proj?->destroy();
		self::$proj = null;

		parent::tearDownAfterClass();
	}

	public function testEnablesThePluginAndRunsItsStepWithWhatFollowsTheDashes(): void
	{
		$proj = self::project();

		$proj->oz('plugins', 'add', self::PACKAGE, '--', '--word=hello')->mustRun();

		$list = $proj->oz('plugins', 'list', '--json');
		$list->mustRun();

		$plugins = \json_decode($list->getOutput(), true)['data']['plugins'] ?? null;

		self::assertIsArray($plugins);
		self::assertContains(
			[self::PLUGIN, true],
			\array_map(static fn (array $row): array => [$row['class'] ?? null, $row['enabled'] ?? null], $plugins)
		);

		$record = $proj->getPath() . '/after-create.json';

		self::assertFileExists($record);
		self::assertSame(['word' => 'hello'], \json_decode((string) \file_get_contents($record), true));
	}

	public function testRefusesAnUnmarkedPackage(): void
	{
		$proc = self::project()->oz('plugins', 'add', 'silassare/ozone');
		$proc->run();

		self::assertNotSame(0, $proc->getExitCode());
		self::assertStringContainsString(
			'The package "silassare/ozone" is not an OZone package',
			$proc->getErrorOutput() . $proc->getOutput()
		);
	}

	public function testRefusesWhatIsNotAPackageName(): void
	{
		$proc = self::project()->oz('plugins', 'add', '../../etc');
		$proc->run();

		self::assertNotSame(0, $proc->getExitCode());
		self::assertStringContainsString(
			'is not a Composer package name',
			$proc->getErrorOutput() . $proc->getOutput()
		);
	}

	private static function project(): OZTestProject
	{
		$project = self::$proj;

		self::assertNotNull($project, 'The test project was not created.');

		return $project;
	}
}
