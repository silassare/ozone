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
use PDO;
use OZONE\Core\App\InstanceLayout;
use OZONE\Core\Utils\Env;
use OZONE\Core\Cli\Deploy\ReleaseLayout;
use OZONE\Core\Testing\DbTestConfig;
use OZONE\Core\Testing\OZTestProject;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Deploys for real: a local git repository is released into a deploy root, the `current` symlink is
 * swapped, a second release is deployed over it, and a rollback puts the first one back.
 *
 * The project is a real OZone project, but `composer install` and the migrations are skipped
 * (`--skip-migrations`, and a `vendor/` the checkout already carries) so the test exercises the
 * release mechanics -- the layout, the shared state, the atomic swap, the pruning and the rollback
 * -- without a network or a database server.
 *
 * @internal
 */
#[CoversNothing]
final class DeployRunTest extends TestCase
{
	private static OZTestProject $proj;

	private static string $root  = '';
	private static string $repo  = '';

	/**
	 * Each release's build directory, taken while that release is on disk: the key is its real path,
	 * which a release that has been pruned no longer has.
	 *
	 * @var array<string, string>
	 */
	private static array $build_dirs = [];

	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$proj = OZTestProject::create('deploy-run-test');

		$base       = \dirname(self::$proj->getPath());

		// A database a release reaches, as every real one does: the release checks itself on its
		// server before it serves (`oz doctor check`), and a project whose database does not answer
		// is one it refuses. A file, so the suite still needs no database server.
		self::$proj->writeEnv(DbTestConfig::sqlite($base . \DIRECTORY_SEPARATOR . 'deploy-run.db')->toEnvArray());
		self::$repo = $base . \DIRECTORY_SEPARATOR . 'deploy-run-repo.git';
		self::$root = $base . \DIRECTORY_SEPARATOR . 'deploy-run-root';

		self::rmdir(self::$repo);
		self::rmdir(self::$root);

		// A real repository, so the checkout (init, fetch, checkout) is exercised as it is in production.
		// The fixture owns it: a leftover .git from an interrupted run would make the commit below
		// a no-op and fail with "nothing to commit".
		$project = self::$proj->getPath();

		self::rmdir($project . \DIRECTORY_SEPARATOR . '.git');
		self::git(['init', '--quiet', '--initial-branch=main'], $project);
		self::git(['config', 'user.email', 'test@example.com'], $project);
		self::git(['config', 'user.name', 'Test'], $project);
		self::git(['add', '-A'], $project);
		self::git(['commit', '--quiet', '-m', 'first'], $project);
		self::git(['clone', '--quiet', '--bare', $project, self::$repo], $base);

		// `.env` is not in the repository (it holds the app secret and the database password), so it
		// lives in the deploy root and every release is linked to it -- which is what an operator
		// does once, by hand, before the first deploy.
		\mkdir(self::$root, 0o775, true);
		\copy($project . \DIRECTORY_SEPARATOR . '.env', self::$root . \DIRECTORY_SEPARATOR . '.env');
	}

	#[Override]
	public static function tearDownAfterClass(): void
	{
		self::rmdir(self::$root);
		self::rmdir(self::$repo);
		$db = \dirname(self::$proj->getPath()) . \DIRECTORY_SEPARATOR . 'deploy-run.db';

		if (\is_file($db)) {
			\unlink($db);
		}

		self::$proj->destroy();

		parent::tearDownAfterClass();
	}

	public function testDryRunTouchesNothing(): void
	{
		$proc = self::deploy(['--dry-run']);
		$proc->mustRun();

		self::assertStringContainsString('go-live', $proc->getOutput());
		self::assertDirectoryDoesNotExist(ReleaseLayout::releasesDir(self::$root));
	}

	/**
	 * The release's `oz` commands run with the PHP of the host: on this machine, the one running
	 * `oz`, unless `--php` names another, which must be an executable file there.
	 */
	public function testTheReleaseRunsWithThePhpOfTheHost(): void
	{
		// The steps are printed wrapped to the terminal's width.
		$said = static fn (Process $proc): string => (string) \preg_replace(
			'~\s+~',
			' ',
			$proc->getOutput() . $proc->getErrorOutput()
		);

		$proc = self::deploy(['--dry-run']);
		$proc->mustRun();

		self::assertStringContainsString(' && ' . \escapeshellarg(\PHP_BINARY) . ' ', $said($proc));

		// Another path to the same PHP, so the release could run with it: what is named is used.
		$link = \dirname(self::$root) . \DIRECTORY_SEPARATOR . 'deploy-run-php';

		@\unlink($link);
		\symlink(\PHP_BINARY, $link);

		try {
			$proc = self::deploy(['--dry-run', '--php=' . $link]);
			$proc->mustRun();

			self::assertStringContainsString(' && ' . \escapeshellarg($link) . ' ', $said($proc));
			self::assertStringNotContainsString(\escapeshellarg(\PHP_BINARY), $said($proc));
		} finally {
			\unlink($link);
		}

		$proc = self::deploy(['--dry-run', '--php=/nowhere/php']);
		$proc->run();

		self::assertNotSame(0, $proc->getExitCode());
		self::assertStringContainsString(
			'--php is "/nowhere/php", which is not the absolute path of an executable file on this machine',
			$said($proc)
		);
		self::assertDirectoryDoesNotExist(ReleaseLayout::releasesDir(self::$root));
	}

	public function testADeployRootWithoutTheSharedEnvIsRefused(): void
	{
		$env = self::$root . \DIRECTORY_SEPARATOR . '.env';

		\rename($env, $env . '.away');

		try {
			$proc = self::deploy(['--release=no-env']);
			$proc->run();

			$output = (string) \preg_replace('~\s+~', ' ', $proc->getOutput() . $proc->getErrorOutput());

			self::assertNotSame(0, $proc->getExitCode());
			self::assertStringContainsString('.env', $output);
			self::assertDirectoryDoesNotExist(
				ReleaseLayout::releaseDir(self::$root, 'no-env'),
				'nothing must be created when the root is not ready'
			);
		} finally {
			\rename($env . '.away', $env);
		}
	}

	public function testFirstReleaseGoesLive(): void
	{
		$proc = self::deploy(['--release=r1']);
		$proc->mustRun();

		self::assertDirectoryExists(ReleaseLayout::releaseDir(self::$root, 'r1'));
		self::assertSame('r1', ReleaseLayout::currentRelease(self::$root));

		// The state and the secrets live beside the releases; the release only links to them.
		foreach (\array_merge(ReleaseLayout::sharedDirs(), ReleaseLayout::sharedFiles()) as $dir) {
			self::assertFileExists(self::$root . \DIRECTORY_SEPARATOR . $dir);
			self::assertTrue(
				\is_link(ReleaseLayout::releaseDir(self::$root, 'r1') . \DIRECTORY_SEPARATOR . $dir),
				$dir . ' must be a link inside the release'
			);
		}

		// `oz project link` ran inside the release, so the public files are reachable.
		$link = ReleaseLayout::releaseDir(self::$root, 'r1') . \DIRECTORY_SEPARATOR . 'public'
			. \DIRECTORY_SEPARATOR . 'static';

		self::assertTrue(\is_link($link), 'public/static must be linked in the release');
		self::assertSame(
			\realpath(self::$root . \DIRECTORY_SEPARATOR . 'data' . \DIRECTORY_SEPARATOR . 'root'
				. \DIRECTORY_SEPARATOR . 'static'),
			\realpath((string) \readlink($link)),
			'it must resolve into the shared data directory, not into the release'
		);
	}

	public function testAFileWrittenByOneReleaseIsSeenByTheNext(): void
	{
		// The point of sharing data/: an upload does not belong to the release that received it.
		$uploads = self::$root . \DIRECTORY_SEPARATOR . 'data' . \DIRECTORY_SEPARATOR . 'root'
			. \DIRECTORY_SEPARATOR . 'static';

		\file_put_contents($uploads . \DIRECTORY_SEPARATOR . 'kept.txt', 'survives a deploy');

		self::deploy(['--release=r2'])->mustRun();

		self::assertSame('r2', ReleaseLayout::currentRelease(self::$root));

		$through_new_release = ReleaseLayout::releaseDir(self::$root, 'r2') . \DIRECTORY_SEPARATOR
			. 'public' . \DIRECTORY_SEPARATOR . 'static' . \DIRECTORY_SEPARATOR . 'kept.txt';

		self::assertSame('survives a deploy', \file_get_contents($through_new_release));
	}

	public function testEachReleaseGeneratesIntoItsOwnBuildDirectory(): void
	{
		$r1 = ReleaseLayout::releaseDir(self::$root, 'r1');
		$r2 = ReleaseLayout::releaseDir(self::$root, 'r2');

		$build = self::$root . \DIRECTORY_SEPARATOR . InstanceLayout::DIR . \DIRECTORY_SEPARATOR
			. InstanceLayout::BUILD . \DIRECTORY_SEPARATOR;

		// The shape of a generated class comes from the Gobl and code generator in the release's own
		// vendor/, so two releases on disk at once cannot share one directory for them.
		self::assertNotSame(InstanceLayout::releaseKey($r1), InstanceLayout::releaseKey($r2));

		foreach (['r1' => $r1, 'r2' => $r2] as $name => $release) {
			$dir = $build . InstanceLayout::releaseKey($release);

			self::$build_dirs[$name] = $dir;

			self::assertDirectoryExists($dir, $name . ' must have a build directory of its own');
			self::assertDirectoryExists(
				$dir . \DIRECTORY_SEPARATOR . InstanceLayout::BUILD_PLUGINS . \DIRECTORY_SEPARATOR
					. 'OZONE' . \DIRECTORY_SEPARATOR . 'Core' . \DIRECTORY_SEPARATOR . 'Db',
				$name . ' must hold the ORM classes its own deploy generated'
			);
		}
	}

	public function testAGeneratedClassLeftByAnOlderLayoutDoesNotStopACommand(): void
	{
		// What a deploy root carries after an OZone that kept the generated classes in one shared
		// directory: a class whose shape is that of the release that generated it. Loading this one
		// is a fatal error, not an exception -- PHP refuses a constant redeclared without the type
		// its parent now gives it -- so nothing could catch it and every `oz` command died with it,
		// including the one command that regenerates the classes.
		$stale = self::$root . \DIRECTORY_SEPARATOR . InstanceLayout::DIR . \DIRECTORY_SEPARATOR
			. InstanceLayout::BUILD . \DIRECTORY_SEPARATOR . InstanceLayout::BUILD_PLUGINS
			. \DIRECTORY_SEPARATOR . 'OZONE' . \DIRECTORY_SEPARATOR . 'Core' . \DIRECTORY_SEPARATOR
			. 'Db' . \DIRECTORY_SEPARATOR . 'Base';

		\mkdir($stale, 0o775, true);
		\file_put_contents(
			$stale . \DIRECTORY_SEPARATOR . 'OZSessionsQueryBase.php',
			"<?php\n\nnamespace OZONE\\Core\\Db\\Base;\n\n"
				. "class OZSessionsQueryBase extends \\Gobl\\ORM\\ORMTableQuery\n{\n"
				. "\tprotected const FILTER_METHODS = [];\n}\n"
		);

		$release = ReleaseLayout::releaseDir(self::$root, (string) ReleaseLayout::currentRelease(self::$root));
		$proc    = self::ozIn($release, ['db', 'build', '--build-all', '--class-only']);
		$proc->run();

		self::assertSame(
			0,
			$proc->getExitCode(),
			'the stale class is in no release\'s directory, so nothing loads it: '
				. $proc->getOutput() . $proc->getErrorOutput()
		);

		// And it is left where it is: a release still running the older OZone reads it.
		self::assertFileExists($stale . \DIRECTORY_SEPARATOR . 'OZSessionsQueryBase.php');
	}

	/**
	 * A release named like one still on disk would be checked out over it: refused before anything
	 * is written, naming the release and its directory.
	 */
	public function testAReleaseNameStillOnDiskIsRefused(): void
	{
		$live = ReleaseLayout::currentRelease(self::$root);

		self::assertNotNull($live);

		$proc = self::deploy(['--release=' . $live]);
		$proc->run();

		$said = (string) \preg_replace('~\s+~', ' ', $proc->getOutput() . $proc->getErrorOutput());

		self::assertNotSame(0, $proc->getExitCode());
		self::assertStringContainsString(
			\sprintf('The release "%s" already exists: %s', $live, ReleaseLayout::releaseDir(self::$root, $live)),
			$said
		);
		self::assertSame($live, ReleaseLayout::currentRelease(self::$root));
	}

	/**
	 * A release name used before, whose directory is gone but whose build output is not, would read
	 * what that release generated: the classes of another `vendor/`, which kill every command at
	 * bootstrap, the one that regenerates them included. Refused before the checkout.
	 */
	public function testAReleaseNameWhoseBuildOutputIsStillThereIsRefused(): void
	{
		$name    = 'reused';
		$release = ReleaseLayout::releaseDir(self::$root, $name);
		$live    = ReleaseLayout::currentRelease(self::$root);

		// The key is the release's real path, so the directory is made to take it, then removed by
		// hand as an operator would, leaving what it compiled behind.
		\mkdir($release, 0o775, true);
		$build = InstanceLayout::buildPath(self::$root, InstanceLayout::releaseKey($release));
		\rmdir($release);

		$stale = $build . \DIRECTORY_SEPARATOR . InstanceLayout::BUILD_PLUGINS . \DIRECTORY_SEPARATOR . 'OZONE'
			. \DIRECTORY_SEPARATOR . 'Core' . \DIRECTORY_SEPARATOR . 'Db' . \DIRECTORY_SEPARATOR . 'Base';

		\mkdir($stale, 0o775, true);
		\file_put_contents(
			$stale . \DIRECTORY_SEPARATOR . 'OZSessionsQueryBase.php',
			"<?php\n\nnamespace OZONE\\Core\\Db\\Base;\n\n"
				. "class OZSessionsQueryBase extends \\Gobl\\ORM\\ORMTableQuery\n{\n"
				. "\tprotected const FILTER_METHODS = [];\n}\n"
		);

		try {
			$proc = self::deploy(['--release=' . $name]);
			$proc->run();

			$said = (string) \preg_replace('~\s+~', ' ', $proc->getOutput() . $proc->getErrorOutput());

			self::assertNotSame(0, $proc->getExitCode(), $said);
			self::assertStringContainsString(
				\sprintf('The release "%s" was deployed here before: its build output is still at %s', $name, $build),
				$said
			);
			self::assertDirectoryDoesNotExist($release, 'refused before the checkout');
			self::assertSame($live, ReleaseLayout::currentRelease(self::$root));
		} finally {
			self::rmdir($build);
			self::rmdir($release);
		}
	}

	public function testRollbackPutsThePreviousReleaseBack(): void
	{
		self::assertSame('r2', ReleaseLayout::currentRelease(self::$root));
		self::assertSame('r1', ReleaseLayout::previousRelease(self::$root));

		$proc = self::oz(['deploy', 'rollback', '--root=' . self::$root]);
		$proc->mustRun();

		self::assertSame('r1', ReleaseLayout::currentRelease(self::$root));
		self::assertStringContainsString('No release left behind ran migrations', $proc->getOutput());

		// Both releases are still there: a rollback moves a symlink, it does not delete anything.
		self::assertDirectoryExists(ReleaseLayout::releaseDir(self::$root, 'r2'));
	}

	public function testReleasesAreListedWithTheLiveOneMarked(): void
	{
		$proc = self::oz(['deploy', 'releases', '--root=' . self::$root]);
		$proc->mustRun();

		$output = $proc->getOutput();

		self::assertStringContainsString('r1', $output);
		self::assertStringContainsString('r2', $output);
		self::assertMatchesRegularExpression('~\*\s+r1~', $output, 'the live release is marked');
	}

	public function testPruningKeepsTheNewestReleasesAndTheLiveOne(): void
	{
		// Pruning runs last, so `current` already points at the new release by then: with --keep=1
		// the new one is both the newest and the live one, and the older ones go.
		self::deploy(['--release=r3', '--keep=1'])->mustRun();

		self::assertSame('r3', ReleaseLayout::currentRelease(self::$root));
		self::assertDirectoryExists(ReleaseLayout::releaseDir(self::$root, 'r3'));
		self::assertSame(['r3'], ReleaseLayout::releases(self::$root));

		// And what `current` resolves to is still there, which is the property that matters: the
		// command excludes it explicitly, so a live release is never removed even if the count says
		// it should be (asserted on the command itself in ReleaserTest).
		self::assertDirectoryExists(
			(string) \realpath(ReleaseLayout::currentLink(self::$root)),
			'the live release must survive its own prune'
		);
	}

	public function testThePruneRemovesTheBuildOutputOfTheReleasesItRemoves(): void
	{
		$build = self::$root . \DIRECTORY_SEPARATOR . InstanceLayout::DIR . \DIRECTORY_SEPARATOR
			. InstanceLayout::BUILD . \DIRECTORY_SEPARATOR;

		// The deploy of r3 kept one release: r1 and r2 went, and what they compiled went with them, in
		// the same step. Nothing else would remove it before the next deploy's build.
		self::assertSame(['r3'], ReleaseLayout::releases(self::$root));
		self::assertCount(2, self::$build_dirs, 'the directories of r1 and r2, taken while they existed');

		foreach (self::$build_dirs as $name => $dir) {
			self::assertDirectoryDoesNotExist($dir, $name . ' was pruned, and what it compiled with it');
		}

		self::assertDirectoryExists(
			$build . InstanceLayout::releaseKey(ReleaseLayout::releaseDir(self::$root, 'r3')),
			'the live release keeps what it compiled'
		);
	}

	/**
	 * What a deployment made directly under `build/` before the output was keyed by release is read by
	 * a release of that time, which has no build directory of its own: kept while one is on disk, and
	 * removed by the first build that finds none.
	 */
	public function testTheBuildOutputMadeBeforeItWasKeyedGoesOnceNoReleaseReadsIt(): void
	{
		$build = self::$root . \DIRECTORY_SEPARATOR . InstanceLayout::DIR . \DIRECTORY_SEPARATOR
			. InstanceLayout::BUILD . \DIRECTORY_SEPARATOR;
		$old   = $build . InstanceLayout::BUILD_PLUGINS . \DIRECTORY_SEPARATOR . 'OZONE' . \DIRECTORY_SEPARATOR
			. 'Core' . \DIRECTORY_SEPARATOR . 'Db' . \DIRECTORY_SEPARATOR . 'Base';
		$map   = $build . 'classmap.' . \str_repeat('0', 32) . '.php';

		@\mkdir($old, 0o775, true);
		\file_put_contents($old . \DIRECTORY_SEPARATOR . 'OZSessionsQueryBase.php', "<?php\n");
		\file_put_contents($map, "<?php\n\nreturn [];\n");

		// A release of that time: on disk, sorted first, and without a build directory of its own.
		$unkeyed = ReleaseLayout::releaseDir(self::$root, 'a0-unkeyed');

		\mkdir($unkeyed, 0o775, true);

		self::deploy(['--release=r3b'])->mustRun();

		self::assertDirectoryExists($old, 'a release on disk may still read it');
		self::assertFileExists($map);

		// Gone as a prune would remove it.
		self::rmdir($unkeyed);

		self::deploy(['--release=r3c'])->mustRun();

		self::assertDirectoryDoesNotExist($build . InstanceLayout::BUILD_PLUGINS, 'no release on disk reads it');
		self::assertFileDoesNotExist($map);
		self::assertDirectoryExists(
			$build . InstanceLayout::releaseKey(ReleaseLayout::releaseDir(self::$root, 'r3c')),
			'what is keyed stays'
		);
	}

	public function testAFailedHealthCheckRollsTheReleaseBack(): void
	{
		$live = (string) ReleaseLayout::currentRelease(self::$root);

		// A URL nothing answers: the release goes live, fails its check, and is rolled back.
		$proc = self::deploy(['--release=r4', '--health-url=http://127.0.0.1:1/health']);
		$proc->run();

		self::assertNotSame(0, $proc->getExitCode());
		self::assertSame(
			$live,
			ReleaseLayout::currentRelease(self::$root),
			'current must be back on the release that was serving'
		);
	}

	/**
	 * Checked on its server before it serves: a release whose database does not answer there stops
	 * at the doctor, never goes live, and the one serving keeps serving.
	 */
	public function testAReleaseTheDoctorFailsOnItsServerNeverGoesLive(): void
	{
		$live = (string) ReleaseLayout::currentRelease(self::$root);
		$env  = self::$root . \DIRECTORY_SEPARATOR . '.env';
		$kept = (string) \file_get_contents($env);

		$moved = (string) \preg_replace('~^OZ_DB_HOST=.*$~m', 'OZ_DB_HOST=/nowhere/at/all/deploy-run.db', $kept);

		self::assertNotSame($kept, $moved);

		\file_put_contents($env, $moved);

		try {
			$proc = self::deploy(['--release=r5', '--skip-migrations']);
			$proc->run();

			self::assertNotSame(0, $proc->getExitCode());
			self::assertStringContainsString('Deploy step "doctor" failed', $proc->getErrorOutput());
			// And why: the check it was refused on, as the doctor said it.
			self::assertStringContainsString('Database: Check the OZ_DB_* values', $proc->getErrorOutput());
			self::assertSame($live, ReleaseLayout::currentRelease(self::$root));
		} finally {
			\file_put_contents($env, $kept);
		}
	}

	public function testMaintenanceHoldsTheDeployAndEndsWithIt(): void
	{
		$proc = self::deploy(['--release=m1', '--maintenance', '--retry-after=60']);
		$proc->mustRun();

		$output = (string) \preg_replace('~\s+~', ' ', $proc->getOutput());

		self::assertStringContainsString('maintenance on --pause-jobs --retry-after=60', $output);
		self::assertStringContainsString('maintenance-on: ok', $output);
		self::assertStringContainsString('maintenance-off: ok', $output);
		self::assertSame('m1', ReleaseLayout::currentRelease(self::$root));
		self::assertFileDoesNotExist(self::maintenanceFile());
	}

	public function testAFailureWhileHeldLeavesMaintenanceOnAndSaysSo(): void
	{
		// A live release the failed one is rolled back to, whatever ran before this test.
		self::deploy(['--release=m2-live'])->mustRun();

		$live = (string) ReleaseLayout::currentRelease(self::$root);

		// No such unit: the restart fails after the swap, while the maintenance holds.
		$proc = self::deploy(['--release=m2', '--maintenance', '--restart=oz-no-such-unit.service']);
		$proc->run();

		$output = (string) \preg_replace('~\s+~', ' ', $proc->getOutput() . $proc->getErrorOutput());

		try {
			self::assertNotSame(0, $proc->getExitCode());
			self::assertStringContainsString('maintenance-on: ok', $output);
			self::assertStringContainsString('MAINTENANCE IS STILL ON', $output);
			self::assertFileExists(self::maintenanceFile());
			self::assertSame($live, ReleaseLayout::currentRelease(self::$root), 'rolled back, still held');
		} finally {
			self::ozIn(ReleaseLayout::currentLink(self::$root), ['maintenance', 'off'])->mustRun();
		}

		self::assertFileDoesNotExist(self::maintenanceFile());
	}

	public function testALiveReleaseThatCannotHoldAMaintenanceRefusesIt(): void
	{
		$live    = (string) ReleaseLayout::currentRelease(self::$root);
		$current = ReleaseLayout::currentLink(self::$root);
		$old     = ReleaseLayout::releaseDir(self::$root, 'old-oz');

		// A release whose `oz` predates maintenance mode, and answers it as an unknown command.
		\mkdir($old . '/vendor/bin', 0o775, true);
		\file_put_contents(
			$old . '/vendor/bin/oz',
			"<?php\necho '  unknown command: ' . (\$argv[1] ?? '') . \"\\n\";\nexit(1);\n"
		);
		\unlink($current);
		\symlink($old, $current);

		try {
			$proc = self::deploy(['--release=m3', '--maintenance']);
			$proc->run();

			$output = (string) \preg_replace('~\s+~', ' ', $proc->getOutput() . $proc->getErrorOutput());

			self::assertNotSame(0, $proc->getExitCode());
			self::assertStringContainsString('--maintenance refused: the live release "old-oz"', $output);
			self::assertStringContainsString('unknown command: maintenance', $output);
			self::assertDirectoryDoesNotExist(ReleaseLayout::releaseDir(self::$root, 'm3'), 'nothing is created');
			self::assertFileDoesNotExist(self::maintenanceFile());
		} finally {
			\unlink($current);
			\symlink(ReleaseLayout::releaseDir(self::$root, $live), $current);
			self::rmdir($old);
		}
	}

	public function testRetryAfterNeedsMaintenance(): void
	{
		$proc = self::deploy(['--release=m4', '--retry-after=60']);
		$proc->run();

		self::assertNotSame(0, $proc->getExitCode());
		self::assertStringContainsString('it needs --maintenance', $proc->getOutput());
		self::assertDirectoryDoesNotExist(ReleaseLayout::releaseDir(self::$root, 'm4'));
	}

	/**
	 * A release given its own `.env` on the standard input holds it, readable by its owner alone,
	 * and links none: what it says is never printed.
	 */
	public function testAReleaseGivenItsOwnEnvHoldsItAndLinksNone(): void
	{
		$env     = (string) \file_get_contents(self::$root . \DIRECTORY_SEPARATOR . '.env');
		$content = $env . \PHP_EOL . 'OZ_DEPLOY_PROBE="never-printed-value"' . \PHP_EOL;
		$proc    = self::deploy(['--release=e1', '--env-file=-']);

		$proc->setInput($content);
		$proc->mustRun();

		$file = ReleaseLayout::releaseDir(self::$root, 'e1') . \DIRECTORY_SEPARATOR . '.env';

		self::assertSame('e1', ReleaseLayout::currentRelease(self::$root));
		self::assertFalse(\is_link($file), 'the release holds its own .env');
		self::assertStringEqualsFile($file, $content);
		self::assertSame(0o600, \fileperms($file) & 0o777);
		self::assertStringNotContainsString('never-printed-value', $proc->getOutput() . $proc->getErrorOutput());
	}

	/**
	 * In JSON mode a failed deploy answers one object saying where it failed and where `current` is.
	 */
	public function testAFailedDeployAnswersInJsonWhereItFailed(): void
	{
		self::deploy(['--release=j1'])->mustRun();

		$proc = self::deploy(['--release=j2', '--health-url=http://127.0.0.1:1/health', '--json']);
		$proc->run();

		$answer = \json_decode($proc->getOutput(), true);

		self::assertNotSame(0, $proc->getExitCode());
		self::assertIsArray($answer);
		self::assertSame(1, $answer['error']);
		self::assertSame('health', $answer['data']['failed_step']);
		self::assertSame('j1', $answer['data']['rolled_back_to']);
		self::assertSame('j1', $answer['data']['live']);
	}

	/**
	 * Each release says where it came from: the repository, the ref, and the commit checked out.
	 */
	public function testReleasesAreListedWithTheirRecords(): void
	{
		self::deploy(['--release=rec1'])->mustRun();

		$proc = self::oz(['deploy', 'releases', '--root=' . self::$root, '--json']);
		$proc->mustRun();

		$record = \json_decode($proc->getOutput(), true)['data']['records']['rec1'] ?? null;

		self::assertIsArray($record);
		self::assertSame('repository', $record['source']);
		self::assertSame('main', $record['ref']);
		self::assertMatchesRegularExpression('~^[0-9a-f]{40}$~', (string) $record['commit']);
	}

	/**
	 * The status asks the live release itself for its maintenance, its cron and its queues.
	 */
	public function testTheStatusIsAskedOfTheLiveRelease(): void
	{
		self::deploy(['--release=st1'])->mustRun();

		$proc = self::oz(['deploy', 'status', '--root=' . self::$root, '--json']);
		$proc->mustRun();

		$data = \json_decode($proc->getOutput(), true)['data'] ?? null;

		self::assertIsArray($data);
		self::assertSame('st1', $data['current']);
		self::assertSame('repository', $data['record']['source']);
		self::assertArrayHasKey('maintenance', $data['maintenance']);
		// The migrations are skipped: cron still says how it runs, and why its ticks are unknown.
		self::assertArrayHasKey('mode', $data['cron'], \json_encode($data['cron']) ?: '');
		self::assertNull($data['cron']['last_tick']);
		self::assertIsString($data['cron']['state_error']);
		self::assertArrayHasKey('stores', $data['jobs']);
	}

	/**
	 * The logs are the files of the shared `.ozone/logs`, shown by name and never by path.
	 */
	public function testTheLogsAreListedAndShownByName(): void
	{
		$dir = InstanceLayout::path(self::$root, InstanceLayout::LOGS);

		@\mkdir($dir, 0o775, true);
		\file_put_contents($dir . '/probe.log', "first\nsecond\nlast\n");

		$list = self::oz(['deploy', 'logs', '--root=' . self::$root, '--json']);
		$list->mustRun();

		self::assertContains('probe.log', \array_column(\json_decode($list->getOutput(), true)['data']['files'], 'name'));

		$shown = self::oz(['deploy', 'logs', '--root=' . self::$root, '--file=probe.log', '--lines=2', '--json']);
		$shown->mustRun();

		self::assertSame(['second', 'last'], \json_decode($shown->getOutput(), true)['data']['lines']);

		$refused = self::oz(['deploy', 'logs', '--root=' . self::$root, '--file=../../.env']);
		$refused->run();

		self::assertNotSame(0, $refused->getExitCode());
		self::assertStringNotContainsString('OZ_DB', $refused->getOutput() . $refused->getErrorOutput());
	}

	/**
	 * A release whose migrations run backs the database up first, into the deploy root, streaming
	 * each step as a JSON line while it runs; a rollback leaving it restores that backup, so what was
	 * written since is gone; and a rollback whose backup was cut short is refused unless it moves the
	 * code alone.
	 */
	public function testARollbackRestoresTheDatabaseOfBeforeTheReleasesMigrations(): void
	{
		// A root of its own: the releases of the other tests are named to be read, not to be sorted.
		$root = self::$root . '-db';
		$file = \dirname(self::$proj->getPath()) . \DIRECTORY_SEPARATOR . 'deploy-run.db';
		$run  = static fn (string $release, string ...$more): Process => self::oz([
			'deploy',
			'run',
			'--root=' . $root,
			'--repository=' . self::$repo,
			'--ref=main',
			'--release=' . $release,
			...$more,
		]);
		$put  = static function (string $value) use ($file): void {
			$db = new PDO('sqlite:' . $file);
			$db->exec('CREATE TABLE IF NOT EXISTS copy_marker (v TEXT)');
			$db->exec('INSERT INTO copy_marker (v) VALUES (' . $db->quote($value) . ')');
		};

		self::rmdir($root);
		\mkdir($root, 0o775, true);
		\copy(self::$root . \DIRECTORY_SEPARATOR . '.env', $root . \DIRECTORY_SEPARATOR . '.env');

		try {
			$run('v1', '--skip-migrations')->mustRun();
			$put('before');

			$note = 'Restore "me"';
			$proc = $run('v2', '--note=' . $note, '--json-stream');
			$proc->mustRun();

			$lines  = \array_map(
				static fn (string $line): array => (array) \json_decode($line, true, 512, \JSON_THROW_ON_ERROR),
				\explode("\n", \trim($proc->getOutput()))
			);
			$answer = \array_pop($lines);
			$events = \array_map(static fn (array $e): string => $e['event'] . ':' . ($e['step'] ?? ''), $lines);
			$backup = ReleaseLayout::backupFile($root, 'v2');

			self::assertSame('started:', $events[0]);
			self::assertContains('step_started:backup', $events);
			self::assertContains('step_done:backup', $events);
			self::assertLessThan(
				\array_search('step_started:migrations', $events, true),
				\array_search('step_done:backup', $events, true)
			);
			self::assertArrayNotHasKey('event', $answer, 'the answer is the last line, and no event');
			self::assertSame(0, $answer['error']);
			self::assertSame($backup, $answer['data']['backup']);
			self::assertSame($note, $answer['data']['record']['note']);
			self::assertFileExists($backup);
			self::assertFileExists($backup . '.done');
			self::assertFileExists((string) $answer['data']['log']);

			$put('after');

			$listed = self::oz(['deploy', 'releases', '--root=' . $root, '--json']);
			$listed->mustRun();

			$data   = \json_decode($listed->getOutput(), true)['data'] ?? [];
			$record = $data['records']['v2'] ?? [];

			self::assertSame('v3', $data['next'] ?? null);
			self::assertSame($backup, $record['backup'] ?? null);
			self::assertGreaterThan(0, $record['duration'] ?? 0);
			self::assertNotEmpty($record['steps'] ?? []);

			$back = self::oz(['deploy', 'rollback', '--root=' . $root, '--json']);
			$back->mustRun();

			$rolled = \json_decode($back->getOutput(), true)['data'] ?? [];
			$db     = new PDO('sqlite:' . $file);

			self::assertSame(['release' => 'v2', 'file' => $backup], $rolled['restored'] ?? null);
			self::assertSame('v1', $rolled['live'] ?? null);
			self::assertSame(['before'], $db->query('SELECT v FROM copy_marker')->fetchAll(PDO::FETCH_COLUMN));
			self::assertSame('v1', ReleaseLayout::record($root, 'v2')['rolled_back_to'] ?? null);

			$db = null;

			// A backup cut short is no backup: refused, nothing moved, unless the code alone is moved.
			$run('v3')->mustRun();
			\unlink(ReleaseLayout::backupFile($root, 'v3') . '.done');

			$refused = self::oz(['deploy', 'rollback', '--root=' . $root]);
			$refused->run();

			self::assertNotSame(0, $refused->getExitCode());
			self::assertStringContainsString('--code-only', $refused->getOutput() . $refused->getErrorOutput());
			self::assertSame('v3', ReleaseLayout::currentRelease($root));

			self::oz(['deploy', 'rollback', '--root=' . $root, '--code-only'])->mustRun();

			self::assertSame('v2', ReleaseLayout::currentRelease($root));
		} finally {
			self::rmdir($root);
		}
	}

	/**
	 * A release bringing a table to a database already migrated goes live with the class of that
	 * table: its classes are generated from the schema its migrations leave, not the one they found.
	 */
	public function testATableAddedByAReleaseGoesLiveWithItsClass(): void
	{
		$root    = self::$root . '-classes';
		$file    = \dirname(self::$proj->getPath()) . \DIRECTORY_SEPARATOR . 'deploy-classes.db';
		$project = self::$proj->getPath();
		$run     = static function (string $release) use ($root, $project): string {
			self::git(['add', '-A'], $project);
			self::git(['commit', '--quiet', '-m', $release], $project);
			self::git(['push', '--quiet', self::$repo, 'main'], $project);
			self::oz([
				'deploy',
				'run',
				'--root=' . $root,
				'--repository=' . self::$repo,
				'--ref=main',
				'--release=' . $release,
			])->mustRun();

			return ReleaseLayout::releaseDir($root, $release);
		};

		// A root and a database of its own, both empty: the first release installs, the second migrates.
		self::rmdir($root);
		\is_file($file) && \unlink($file);
		\mkdir($root, 0o775, true);
		\copy(self::$root . \DIRECTORY_SEPARATOR . '.env', $root . \DIRECTORY_SEPARATOR . '.env');
		new Env($root . \DIRECTORY_SEPARATOR . '.env')->patch(DbTestConfig::sqlite($file)->toEnvArray());

		try {
			self::$proj->oz('migrations', 'create', '--label=first')->mustRun();
			$run('c1');

			self::$proj->setSetting('oz.db.schema', 'notes', [
				'plural_name'   => 'notes',
				'singular_name' => 'note',
				'column_prefix' => 'note',
				'columns'       => ['id' => ['type' => 'bigint', 'auto_increment' => true, 'unsigned' => true]],
				'constraints'   => [['type' => 'primary_key', 'columns' => ['id']]],
			]);
			self::$proj->oz('migrations', 'create', '--label=notes')->mustRun();

			$release = $run('c2');
			$tables  = new PDO('sqlite:' . $file)
				->query("SELECT name FROM sqlite_master WHERE type = 'table'")
				->fetchAll(PDO::FETCH_COLUMN);

			self::assertNotEmpty(\preg_grep('~notes$~', $tables) ?: [], 'the migration ran');
			self::assertFileExists($release . '/app/Db/Note.php');
			self::assertFileExists($release . '/app/Db/NotesQuery.php');
		} finally {
			self::rmdir($root);
			\is_file($file) && \unlink($file);
		}
	}

	/**
	 * The maintenance file of the deploy root, shared by its releases.
	 */
	private static function maintenanceFile(): string
	{
		return self::$root . '/data/root/state/maintenance.json';
	}

	/**
	 * @param list<string> $args
	 */
	private static function deploy(array $args): Process
	{
		return self::oz(\array_merge([
			'deploy',
			'run',
			'--root=' . self::$root,
			'--repository=' . self::$repo,
			'--ref=main',
			'--skip-migrations',
		], $args));
	}

	/**
	 * @param list<string> $args
	 */
	private static function oz(array $args): Process
	{
		return new Process(
			[\PHP_BINARY, \dirname(__DIR__, 3) . '/bin/oz', ...$args],
			self::$proj->getPath(),
			null,
			null,
			600.0
		);
	}

	/**
	 * `oz` run from inside a release, as every step of a deploy runs it.
	 *
	 * @param list<string> $args
	 */
	private static function ozIn(string $release, array $args): Process
	{
		return new Process(
			[\PHP_BINARY, \dirname(__DIR__, 3) . '/bin/oz', ...$args],
			$release,
			null,
			null,
			600.0
		);
	}

	/**
	 * @param list<string> $args
	 */
	private static function git(array $args, string $cwd): void
	{
		new Process(['git', ...$args], $cwd, null, null, 120.0)->mustRun();
	}

	private static function rmdir(string $dir): void
	{
		if (!\is_dir($dir)) {
			return;
		}

		new Process(['rm', '-rf', $dir], null, null, null, 120.0)->run();
	}
}
