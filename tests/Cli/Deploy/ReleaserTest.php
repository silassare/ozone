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

use OZONE\Core\Cli\Deploy\ReleaseLayout;
use OZONE\Core\Cli\Deploy\Releaser;
use OZONE\Core\Cli\Server\LocalHost;
use OZONE\Core\Exceptions\RuntimeException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class ReleaserTest.
 *
 * The order of the steps is the safety property of a deploy, so it is asserted rather than assumed:
 * everything that can fail has to happen before the `current` symlink moves.
 *
 * @internal
 */
#[CoversClass(ReleaseLayout::class)]
#[CoversClass(Releaser::class)]
final class ReleaserTest extends TestCase
{
	private const string ROOT = '/srv/app';
	private const string REPO = 'git@example.com:me/app.git';

	public function testEverythingThatCanFailRunsBeforeTheSwap(): void
	{
		$names = self::stepNames(new Releaser(self::ROOT, self::REPO));
		$live  = \array_search('go-live', $names, true);

		self::assertIsInt($live);

		$before_live = [
			'checkout',
			'link-shared',
			'dependencies',
			'link-public',
			'orm',
			'migrations',
			'build',
			Releaser::STEP_DOCTOR,
		];

		foreach ($before_live as $before) {
			$at = \array_search($before, $names, true);

			self::assertIsInt($at, $before . ' is missing');
			self::assertLessThan($live, $at, $before . ' must run before the swap');
		}
	}

	/**
	 * Every `oz` command of a release runs with the PHP of the host it is made on, quoted: what
	 * `oz deploy run` resolved there or was given with `--php`, else this machine's.
	 */
	public function testTheReleaseRunsItsCommandsWithThePhpOfItsHost(): void
	{
		$given    = '/opt/php 8/bin/php';
		$releaser = new Releaser(self::ROOT, self::REPO, php: $given, maintenance: true);
		$oz_steps = [
			'link-public',
			'orm',
			Releaser::STEP_MAINTENANCE_ON,
			'migrations',
			'build',
			Releaser::STEP_DOCTOR,
			Releaser::STEP_MAINTENANCE_OFF,
		];

		self::assertSame($given, $releaser->php());

		foreach ($oz_steps as $name) {
			foreach (self::commandsOf($releaser, $name) as $command) {
				self::assertMatchesRegularExpression(
					'~^cd \'[^\']+\' && \'/opt/php 8/bin/php\' \'[^\']+/vendor/bin/oz\' ~',
					$command,
					$name
				);
			}
		}

		$default = new Releaser(self::ROOT, self::REPO);

		self::assertSame(\PHP_BINARY, $default->php());
		self::assertStringContainsString(
			' && ' . \escapeshellarg(\PHP_BINARY) . ' ',
			self::commandsOf($default, 'link-public')[0]
		);
	}

	/**
	 * The doctor checks the release on its own server, after the build it reads and before it
	 * serves: what a CI machine cannot answer stops the release with the live one untouched.
	 */
	public function testTheDoctorChecksTheReleaseAfterItsBuildAndBeforeItServes(): void
	{
		$releaser = new Releaser(self::ROOT, self::REPO);
		$names    = self::stepNames($releaser);
		$doctor   = (int) \array_search(Releaser::STEP_DOCTOR, $names, true);

		self::assertSame((int) \array_search('build', $names, true) + 1, $doctor);
		self::assertSame((int) \array_search('go-live', $names, true) - 1, $doctor);
		self::assertStringEndsWith(' doctor check', self::commandsOf($releaser, Releaser::STEP_DOCTOR)[0]);
	}

	public function testTheBuildComesAfterTheMigrations(): void
	{
		$names = self::stepNames(new Releaser(self::ROOT, self::REPO));

		// The migrations change a setting the route tables are keyed by.
		self::assertGreaterThan(
			(int) \array_search('migrations', $names, true),
			(int) \array_search('build', $names, true)
		);
	}

	/**
	 * The classes are generated from the schema the database is at: once before the migrations, which
	 * need them to run, and again after, or a table they add goes live without its class.
	 */
	public function testTheClassesAreGeneratedAgainOnceTheMigrationsRan(): void
	{
		$migrating = new Releaser(self::ROOT, self::REPO);
		$names     = self::stepNames($migrating);

		self::assertLessThan(
			(int) \array_search('migrations', $names, true),
			(int) \array_search('orm', $names, true)
		);
		self::assertStringEndsWith(' project build', self::commandsOf($migrating, 'build')[0]);
		self::assertStringEndsWith(
			' project build --skip-orm',
			self::commandsOf(new Releaser(self::ROOT, self::REPO, migrations: false), 'build')[0],
			'with no migration run, the classes are those already generated'
		);
	}

	public function testTheHealthCheckAndTheRestartComeAfterTheSwap(): void
	{
		$names = self::stepNames(new Releaser(
			self::ROOT,
			self::REPO,
			health_url: 'https://example.com/',
			restart: ['app-worker@1']
		));

		$live = (int) \array_search('go-live', $names, true);

		self::assertGreaterThan($live, (int) \array_search('restart', $names, true));
		self::assertGreaterThan($live, (int) \array_search('health', $names, true));
	}

	public function testTheSwapIsAtomic(): void
	{
		$commands = self::commandsOf(new Releaser(self::ROOT, self::REPO), 'go-live');

		// `ln -sfn` onto an existing symlink is not atomic everywhere: a temporary link then a
		// rename is, so a request never sees a missing `current`.
		self::assertCount(2, $commands);
		self::assertStringContainsString('current.new', $commands[0]);
		self::assertStringStartsWith('mv -T ', $commands[1]);
	}

	public function testTheStateDirectoriesAreLinkedNotHeldByTheRelease(): void
	{
		$commands = \implode(' ', self::commandsOf(new Releaser(self::ROOT, self::REPO), 'link-shared'));

		foreach (ReleaseLayout::sharedDirs() as $dir) {
			self::assertStringContainsString("'/srv/app/" . $dir . "'", $commands, $dir);
		}

		// Otherwise a deploy would orphan the state of the previous release.
		self::assertStringContainsString('ln -s ', $commands);
	}

	public function testTheCheckoutFetchesTheRefSoACommitWorks(): void
	{
		$commands = self::commandsOf(new Releaser(self::ROOT, self::REPO, ref: 'a1b2c3d4'), 'checkout');

		self::assertCount(3, $commands);
		self::assertStringStartsWith('git init --quiet ', $commands[0]);
		// `git clone --branch` refuses a commit: the ref is fetched, whatever it names
		self::assertStringContainsString("fetch --quiet --depth 1 '" . self::REPO . "' 'a1b2c3d4'", $commands[1]);
		self::assertStringEndsWith('checkout --quiet FETCH_HEAD', $commands[2]);
		self::assertStringNotContainsString('--branch', \implode(' ', $commands));
	}

	public function testAnArchiveIsUnpackedInsteadOfCheckedOut(): void
	{
		$commands = self::commandsOf(new Releaser(self::ROOT, '', archive: '/tmp/app.tar.gz', release: 'v1'), 'checkout');

		self::assertSame([
			"mkdir -p '/srv/app/releases/v1'",
			"tar -xzf '/tmp/app.tar.gz' -C '/srv/app/releases/v1'",
		], $commands);
	}

	public function testAReleaseNeedsExactlyOneSource(): void
	{
		foreach ([['', ''], [self::REPO, '/tmp/app.tar.gz']] as [$repository, $archive]) {
			try {
				new Releaser(self::ROOT, $repository, archive: $archive)->steps();

				self::fail('a release with ' . ('' === $repository ? 'no' : 'two') . ' sources must be refused');
			} catch (RuntimeException $e) {
				self::assertStringContainsString('exactly one source', $e->getMessage());
			}
		}
	}

	/**
	 * A prebuilt tree installs nothing, and is made readable before anything else runs in it.
	 */
	public function testAPrebuiltTreeInstallsNoDependencyAndIsMadeReadable(): void
	{
		$releaser = new Releaser(self::ROOT, '', archive: '/tmp/dist.tar.gz', release: 'd1', prebuilt: true);
		$names    = self::stepNames($releaser);

		self::assertSame(Releaser::SOURCE_DIST, $releaser->source());
		self::assertNotContains('dependencies', $names);
		self::assertSame(
			['prepare', 'checkout', Releaser::STEP_RECORD, Releaser::STEP_PERMISSIONS, 'link-shared'],
			\array_slice($names, 0, 5)
		);
		self::assertSame(
			["chmod -R u+rwX,go+rX,go-w '/srv/app/releases/d1'"],
			self::commandsOf($releaser, Releaser::STEP_PERMISSIONS)
		);
		self::assertContains('dependencies', self::stepNames(new Releaser(self::ROOT, '', archive: '/tmp/a.tar.gz')));
	}

	/**
	 * Under the umask a hardened server gives its users, 077, a first release was unreadable to the
	 * web server, from the deploy root down, and every file of it was a 403. Whatever the source, the
	 * root and its releases directory let it pass, and the release's tree lets it read; nothing more
	 * is opened than that, and the `.env` keeps its own mode.
	 */
	public function testAReleaseIsReadableByTheWebServerUnderAStrictUmask(): void
	{
		self::assertSame(
			['prepare', 'checkout', Releaser::STEP_RECORD, Releaser::STEP_PERMISSIONS, 'link-shared'],
			\array_slice(self::stepNames(new Releaser(self::ROOT, self::REPO)), 0, 5)
		);

		$umask = \umask(0o077);

		try {
			[$root, $tree] = self::fakeRoot();
			$host          = new LocalHost();

			\mkdir($tree . '/public', 0o700);
			\file_put_contents($tree . '/public/app.css', 'a{}');

			try {
				self::fakeRelease($root, $tree, 'v1')->run($host);

				$release = ReleaseLayout::releaseDir($root, 'v1');

				foreach ([$root, ReleaseLayout::releasesDir($root)] as $dir) {
					self::assertSame(0o011, \fileperms($dir) & 0o011, $dir . ' must let the web server pass');
					self::assertSame(0, \fileperms($dir) & 0o044, $dir . ' must not be listed by others');
				}

				self::assertSame(0o055, \fileperms($release . '/public') & 0o077);
				self::assertSame(0o044, \fileperms($release . '/public/app.css') & 0o077);
				self::assertSame(0, \fileperms($root . '/.env') & 0o077, 'the shared .env keeps its mode');
			} finally {
				$host->run(\sprintf('rm -rf %1$s %2$s %2$s-*.tar.gz', \escapeshellarg($root), \escapeshellarg($tree)));
			}
		} finally {
			\umask($umask);
		}
	}

	/**
	 * Where the project is a directory of the code deployed, the state is linked there and every
	 * `oz` command runs there; the swap still moves `current` to the release itself.
	 */
	public function testTheProjectMayBeADirectoryOfTheRelease(): void
	{
		$releaser = new Releaser(self::ROOT, self::REPO, release: 'p1', maintenance: true, project: 'backend');
		$project  = "'/srv/app/releases/p1/backend'";

		self::assertStringContainsString(
			"ln -s '/srv/app/data' " . "'/srv/app/releases/p1/backend/data'",
			\implode("\n", self::commandsOf($releaser, 'link-shared'))
		);

		foreach (['dependencies', 'link-public', 'orm', 'migrations', 'build', Releaser::STEP_DOCTOR] as $step) {
			self::assertStringStartsWith('cd ' . $project . ' && ', self::commandsOf($releaser, $step)[0], $step);
		}

		self::assertStringContainsString(
			"'/srv/app/releases/p1/backend/vendor/bin/oz' maintenance on",
			self::commandsOf($releaser, Releaser::STEP_MAINTENANCE_ON)[0]
		);
		self::assertSame(
			"ln -sfn '/srv/app/releases/p1' '/srv/app/current.new'",
			self::commandsOf($releaser, Releaser::STEP_GO_LIVE)[0]
		);
	}

	public function testAProjectDirectoryOutsideTheReleaseIsRefused(): void
	{
		foreach (['../up', '/abs', 'a/../b', 'a//b', 'a/'] as $project) {
			try {
				new Releaser(self::ROOT, self::REPO, project: $project);

				self::fail('refused: ' . $project);
			} catch (RuntimeException $e) {
				self::assertStringContainsString('not a relative path inside the release', $e->getMessage());
			}
		}

		self::assertTrue(Releaser::isProjectDir('apps/backend'));
	}

	/**
	 * A release given its own `.env` links none: the file is written into it by the host's secret
	 * writer, so what it holds is in no command, and the deploy root needs no `.env` of its own.
	 */
	public function testAReleaseGivenItsOwnEnvLinksNoneAndNoCommandHoldsIt(): void
	{
		$secret   = 'OZ_DB_PASS="s3cr3t-value"';
		$releaser = new Releaser(self::ROOT, self::REPO, release: 'e1', env: $secret);
		$names    = self::stepNames($releaser);
		$shared   = \implode("\n", self::commandsOf($releaser, 'link-shared'));

		self::assertStringContainsString("rm -rf '/srv/app/releases/e1/.env'", $shared);
		self::assertStringNotContainsString("ln -s '/srv/app/.env'", $shared);
		self::assertSame([], self::commandsOf($releaser, Releaser::STEP_ENV), 'owner alone: nothing to change');
		self::assertSame(
			(int) \array_search('link-shared', $names, true) + 1,
			\array_search(Releaser::STEP_ENV, $names, true)
		);

		foreach ($releaser->steps() as $step) {
			self::assertStringNotContainsString('s3cr3t', \implode("\n", $step->commands) . $step->reason);
		}

		$grouped = new Releaser(self::ROOT, self::REPO, release: 'e1', env: $secret, env_group: 'www-data');

		self::assertSame(
			["chgrp 'www-data' '/srv/app/releases/e1/.env'", "chmod 640 '/srv/app/releases/e1/.env'"],
			self::commandsOf($grouped, Releaser::STEP_ENV)
		);
		self::assertStringContainsString("ln -s '/srv/app/.env'", \implode("\n", self::commandsOf(
			new Releaser(self::ROOT, self::REPO, release: 'e1'),
			'link-shared'
		)));
	}

	public function testAGroupThatIsNoNameIsRefused(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('~is not a group name~');

		new Releaser(self::ROOT, self::REPO, env: 'A=1', env_group: 'www; rm -rf /');
	}

	/**
	 * The record step is a command the host runs: run here for real on a checkout, it writes what
	 * {@see ReleaseLayout::record()} reads, the commit read from the checkout itself.
	 */
	public function testTheRecordSaysWhereTheReleaseCameFrom(): void
	{
		$root = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'oz_record_' . \bin2hex(\random_bytes(6));
		$host = new LocalHost();

		try {
			$git = ReleaseLayout::releaseDir($root, 'g1');

			\mkdir($git, 0o775, true);
			self::mustRun($host, \sprintf(
				'cd %s && git init --quiet && git -c user.email=t@example.com -c user.name=T commit --quiet'
					. ' --allow-empty -m first && git rev-parse HEAD > ../head',
				\escapeshellarg($git)
			));

			$head = \trim((string) \file_get_contents(ReleaseLayout::releasesDir($root) . '/head'));

			self::mustRun($host, self::commandsOf(
				new Releaser($root, self::REPO, ref: 'main', release: 'g1', project: 'backend'),
				Releaser::STEP_RECORD
			)[0]);

			$record = ReleaseLayout::record($root, 'g1');

			self::assertNotNull($record);
			self::assertSame(Releaser::SOURCE_REPOSITORY, $record['source']);
			self::assertSame('main', $record['ref']);
			self::assertSame($head, $record['commit']);
			self::assertSame('backend', $record['project']);
			self::assertEqualsWithDelta(\time(), $record['made_at'], 60);

			// An archive's ref is its commit when it is a full hash, as a caller that made it passes it.
			\mkdir(ReleaseLayout::releaseDir($root, 'a1'));
			self::mustRun($host, self::commandsOf(
				new Releaser($root, '', ref: $head, release: 'a1', archive: '/tmp/x.tar.gz', prebuilt: true),
				Releaser::STEP_RECORD
			)[0]);

			$record = ReleaseLayout::record($root, 'a1');

			self::assertNotNull($record);
			self::assertSame(Releaser::SOURCE_DIST, $record['source']);
			self::assertSame($head, $record['commit']);
			self::assertNull(ReleaseLayout::record($root, 'no-such-release'));
		} finally {
			$host->run(\sprintf('rm -rf %s', \escapeshellarg($root)));
		}
	}

	public function testMigrationsCanBeSkipped(): void
	{
		self::assertNotContains('migrations', self::stepNames(new Releaser(self::ROOT, self::REPO, migrations: false)));
		self::assertContains('migrations', self::stepNames(new Releaser(self::ROOT, self::REPO)));
	}

	public function testMaintenanceHoldsFromBeforeTheMigrationsToAfterTheRestartAndBeforeTheHealthCheck(): void
	{
		$names = self::stepNames(new Releaser(
			self::ROOT,
			self::REPO,
			health_url: 'https://example.com/',
			restart: ['app-worker@1'],
			maintenance: true,
		));

		$on  = \array_search(Releaser::STEP_MAINTENANCE_ON, $names, true);
		$off = \array_search(Releaser::STEP_MAINTENANCE_OFF, $names, true);

		self::assertIsInt($on);
		self::assertIsInt($off);
		// Right before the backup the migrations follow: everything that does not touch the schema ran
		// while the live release still served, and nothing is written between the backup and them.
		self::assertSame((int) \array_search(Releaser::STEP_BACKUP, $names, true) - 1, $on);
		self::assertSame((int) \array_search('migrations', $names, true) - 2, $on);
		self::assertSame((int) \array_search('orm', $names, true) + 1, $on);
		// Off once the new release is live and its workers restarted, and before the health check,
		// which reaches the release as anyone does.
		self::assertGreaterThan((int) \array_search('go-live', $names, true), $off);
		self::assertGreaterThan((int) \array_search('restart', $names, true), $off);
		self::assertLessThan((int) \array_search('health', $names, true), $off);
	}

	public function testMaintenanceIsTurnedOnFromTheNewReleaseWithTheJobsPaused(): void
	{
		$releaser = new Releaser(self::ROOT, self::REPO, release: 'r9', maintenance: true, retry_after: 300);
		$on       = self::commandsOf($releaser, Releaser::STEP_MAINTENANCE_ON);
		$off      = self::commandsOf($releaser, Releaser::STEP_MAINTENANCE_OFF);

		self::assertCount(1, $on);
		self::assertStringStartsWith("cd '/srv/app/releases/r9' && ", $on[0]);
		self::assertStringEndsWith(' maintenance on --pause-jobs --retry-after=300', $on[0]);
		self::assertStringEndsWith(' maintenance off', $off[0]);
		self::assertStringNotContainsString('--retry-after', self::commandsOf(
			new Releaser(self::ROOT, self::REPO, maintenance: true),
			Releaser::STEP_MAINTENANCE_ON
		)[0]);
	}

	public function testNoMaintenanceStepWithoutTheOption(): void
	{
		$names = self::stepNames(new Releaser(self::ROOT, self::REPO));

		self::assertNotContains(Releaser::STEP_MAINTENANCE_ON, $names);
		self::assertNotContains(Releaser::STEP_MAINTENANCE_OFF, $names);
	}

	public function testNoRestartOrHealthStepWithoutOptions(): void
	{
		$names = self::stepNames(new Releaser(self::ROOT, self::REPO));

		self::assertNotContains('restart', $names);
		self::assertNotContains('health', $names);
	}

	public function testPruneNeverRemovesTheLiveRelease(): void
	{
		$prune = self::commandsOf(new Releaser(self::ROOT, self::REPO, keep: 3), 'prune')[0];

		self::assertStringContainsString('head -n -3', $prune);
		self::assertStringContainsString('readlink -f', $prune, 'the live release has to be excluded');
		self::assertStringContainsString("'/srv/app/current'", $prune);
	}

	/**
	 * A release that went live stays live when the prune after it fails: an old release kept one
	 * deploy too long is said, and is no reason to take the new one down. Run for real, on this
	 * machine: a prebuilt archive, `oz` run by a PHP that does nothing, and the previous release
	 * holding a directory its owner cannot empty.
	 */
	public function testAFailedPruneIsReportedAndLeavesTheReleaseLive(): void
	{
		if (\function_exists('posix_geteuid') && 0 === \posix_geteuid()) {
			self::markTestSkipped('Root removes a directory its owner cannot: the prune would not fail.');
		}

		$host = new LocalHost();
		$root = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'oz_prune_' . \bin2hex(\random_bytes(6));
		$tree = $root . '-tree';
		$tar  = $root . '.tar.gz';
		$prev = ReleaseLayout::releaseDir($root, '20260102000000');

		try {
			self::mustRun($host, \sprintf(
				'mkdir -p %1$s %2$s/locked && touch %2$s/locked/file %1$s/index.php && chmod 555 %2$s/locked'
					. ' && ln -s %2$s %3$s && touch %4$s/.env && tar -czf %5$s -C %1$s .',
				\escapeshellarg($tree),
				\escapeshellarg($prev),
				\escapeshellarg(ReleaseLayout::currentLink($root)),
				\escapeshellarg($root),
				\escapeshellarg($tar)
			));

			$releaser = new Releaser(
				$root,
				'',
				'',
				'20260103000000',
				keep: 1,
				migrations: false,
				php: '/bin/true',
				archive: $tar,
				prebuilt: true,
			);

			$ran = $releaser->run($host);

			self::assertSame(
				ReleaseLayout::releaseDir($root, '20260103000000'),
				\readlink(ReleaseLayout::currentLink($root))
			);
			self::assertContains(Releaser::STEP_GO_LIVE, $ran['steps']);
			self::assertNotContains(Releaser::STEP_PRUNE, $ran['steps']);
			self::assertCount(1, $ran['warnings']);
			self::assertSame(Releaser::STEP_PRUNE, $ran['warnings'][0]['step']);
			self::assertStringContainsString('ermission denied', $ran['warnings'][0]['output']);
		} finally {
			$host->run(\sprintf(
				'chmod -R u+w %1$s; rm -rf %1$s %2$s %3$s',
				\escapeshellarg($root),
				\escapeshellarg($tree),
				\escapeshellarg($tar)
			));
		}
	}

	/**
	 * A release that cannot be removed before the last one pruned is still said: the loop's own
	 * status is only its last removal's, which succeeds here.
	 */
	public function testAPruneFailingBeforeItsLastRemovalIsStillReported(): void
	{
		if (\function_exists('posix_geteuid') && 0 === \posix_geteuid()) {
			self::markTestSkipped('Root removes a directory its owner cannot: the prune would not fail.');
		}

		$host   = new LocalHost();
		$root   = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'oz_prune_' . \bin2hex(\random_bytes(6));
		$tree   = $root . '-tree';
		$tar    = $root . '.tar.gz';
		$locked = ReleaseLayout::releaseDir($root, '20260101000000');
		$prev   = ReleaseLayout::releaseDir($root, '20260102000000');

		try {
			self::mustRun($host, \sprintf(
				'mkdir -p %1$s %2$s/locked %3$s && touch %2$s/locked/file %1$s/index.php && chmod 555 %2$s/locked'
					. ' && ln -s %3$s %4$s && touch %5$s/.env && tar -czf %6$s -C %1$s .',
				\escapeshellarg($tree),
				\escapeshellarg($locked),
				\escapeshellarg($prev),
				\escapeshellarg(ReleaseLayout::currentLink($root)),
				\escapeshellarg($root),
				\escapeshellarg($tar)
			));

			$ran = new Releaser(
				$root,
				'',
				'',
				'20260103000000',
				keep: 1,
				migrations: false,
				php: '/bin/true',
				archive: $tar,
				prebuilt: true,
			)->run($host);

			self::assertDirectoryDoesNotExist($prev);
			self::assertCount(1, $ran['warnings']);
			self::assertSame(Releaser::STEP_PRUNE, $ran['warnings'][0]['step']);
		} finally {
			$host->run(\sprintf(
				'chmod -R u+w %1$s; rm -rf %1$s %2$s %3$s',
				\escapeshellarg($root),
				\escapeshellarg($tree),
				\escapeshellarg($tar)
			));
		}
	}

	public function testTheReleaseNameIsSortableAndOverridable(): void
	{
		self::assertMatchesRegularExpression('~^\d{14}$~', new Releaser(self::ROOT, self::REPO)->releaseName());
		self::assertSame('v1', new Releaser(self::ROOT, self::REPO, release: 'v1')->releaseName());
	}

	public function testRollbackToAnUnknownReleaseIsRefused(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('~No such release~');

		new Releaser(self::ROOT, self::REPO)->rollbackSteps('nope');
	}

	public function testReleaseLayoutReadsADeployRoot(): void
	{
		$root = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'oz_release_' . \bin2hex(\random_bytes(6));

		try {
			self::assertFalse(ReleaseLayout::isDeployRoot($root));

			foreach (['20260101000000', '20260102000000', '20260103000000'] as $name) {
				\mkdir(ReleaseLayout::releaseDir($root, $name), 0o775, true);
			}

			self::assertTrue(ReleaseLayout::isDeployRoot($root));
			self::assertSame(
				['20260101000000', '20260102000000', '20260103000000'],
				ReleaseLayout::releases($root)
			);
			self::assertNull(ReleaseLayout::currentRelease($root), 'nothing is live yet');
			self::assertNull(ReleaseLayout::previousRelease($root));

			\symlink(ReleaseLayout::releaseDir($root, '20260103000000'), ReleaseLayout::currentLink($root));

			self::assertSame('20260103000000', ReleaseLayout::currentRelease($root));
			self::assertSame('20260102000000', ReleaseLayout::previousRelease($root));
		} finally {
			@\unlink(ReleaseLayout::currentLink($root));

			foreach (ReleaseLayout::releases($root) as $name) {
				@\rmdir(ReleaseLayout::releaseDir($root, $name));
			}

			@\rmdir(ReleaseLayout::releasesDir($root));
			@\rmdir($root);
		}
	}

	public function testTheOldestReleaseHasNoPrevious(): void
	{
		$root = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'oz_release_' . \bin2hex(\random_bytes(6));

		try {
			\mkdir(ReleaseLayout::releaseDir($root, '20260101000000'), 0o775, true);
			\symlink(ReleaseLayout::releaseDir($root, '20260101000000'), ReleaseLayout::currentLink($root));

			// Rolling back from the first release has nowhere to go, and must not pick itself.
			self::assertNull(ReleaseLayout::previousRelease($root));
		} finally {
			@\unlink(ReleaseLayout::currentLink($root));
			@\rmdir(ReleaseLayout::releaseDir($root, '20260101000000'));
			@\rmdir(ReleaseLayout::releasesDir($root));
			@\rmdir($root);
		}
	}

	/**
	 * Once the maintenance holds, and right before the migrations: nothing is written between the
	 * backup and the migrations that a restore would lose, and the migrations take none of their own.
	 */
	public function testTheDatabaseIsBackedUpIntoTheDeployRootRightBeforeTheMigrations(): void
	{
		$releaser = new Releaser(self::ROOT, self::REPO, release: 'v7', maintenance: true);
		$names    = self::stepNames($releaser);
		$backup   = \array_search(Releaser::STEP_BACKUP, $names, true);

		self::assertIsInt($backup);
		self::assertSame(Releaser::STEP_MIGRATIONS, $names[$backup + 1] ?? null);
		self::assertSame(Releaser::STEP_MAINTENANCE_ON, $names[\max(0, $backup - 1)]);
		self::assertSame(self::ROOT . '/backups/v7.dump', $releaser->backupFile());
		self::assertStringContainsString(
			"db backup --file='/srv/app/backups/v7.dump'",
			self::commandsOf($releaser, Releaser::STEP_BACKUP)[0]
		);
		self::assertStringEndsWith('migrations run --skip-backup', self::commandsOf($releaser, Releaser::STEP_MIGRATIONS)[0]);

		$without = new Releaser(self::ROOT, self::REPO, migrations: false);

		self::assertNotContains(Releaser::STEP_BACKUP, self::stepNames($without));
		self::assertNull($without->backupFile());
	}

	/**
	 * A note holding what a JSON string escapes (a quote, a backslash, a line break) is kept as it was
	 * written: the record of a checkout is a printf format, which reads a backslash as its own.
	 */
	public function testTheRecordKeepsTheNoteAsWritten(): void
	{
		$root = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'oz_note_' . \bin2hex(\random_bytes(6));
		$host = new LocalHost();
		$note = "Fix \"checkout\"\nC:\\path 100%";

		try {
			$git = ReleaseLayout::releaseDir($root, 'n1');

			\mkdir($git, 0o775, true);
			self::mustRun($host, \sprintf(
				'cd %s && git init --quiet && git -c user.email=t@example.com -c user.name=T commit --quiet'
					. ' --allow-empty -m first',
				\escapeshellarg($git)
			));
			self::mustRun($host, self::commandsOf(
				new Releaser($root, self::REPO, release: 'n1', note: $note),
				Releaser::STEP_RECORD
			)[0]);

			$record = ReleaseLayout::record($root, 'n1');

			self::assertNotNull($record);
			self::assertSame($note, $record['note']);
			self::assertSame(ReleaseLayout::backupFile($root, 'n1'), $record['backup']);
			self::assertSame(ReleaseLayout::logFile($root, 'n1'), $record['log']);
		} finally {
			$host->run(\sprintf('rm -rf %s', \escapeshellarg($root)));
		}
	}

	/**
	 * A run is timed step by step, logged, and its record completed; a step failing once the
	 * database is backed up restores it, with the `oz` of the release that took the backup, and a
	 * release that never went live leaves `current` where it was.
	 */
	public function testAFailureAfterTheBackupRestoresTheDatabase(): void
	{
		[$root, $tree, $calls] = self::fakeRoot();
		$host                  = new LocalHost();

		try {
			$first = self::fakeRelease($root, $tree, 'v1')->run($host);

			self::assertSame(ReleaseLayout::releaseDir($root, 'v1'), \readlink(ReleaseLayout::currentLink($root)));
			self::assertFileExists($root . '/backups/v1.dump');
			self::assertContains(Releaser::STEP_BACKUP, $first['steps']);
			self::assertSame($root . '/backups/v1.dump', $first['backup']);
			self::assertFileExists($first['log']);
			self::assertStringContainsString('> backup:', (string) \file_get_contents($first['log']));

			$record = ReleaseLayout::record($root, 'v1');

			self::assertNotNull($record);
			self::assertSame('Fast', $record['note']);
			self::assertIsFloat($record['duration']);
			self::assertSame($first['steps'], \array_column((array) $record['steps'], 'name'));

			// The doctor refuses the second release: its backup is restored, and v1 serves on.
			\touch($tree . '/fail-doctor');

			try {
				self::fakeRelease($root, $tree, 'v2')->run($host);
				self::fail('The doctor was to fail the release.');
			} catch (RuntimeException $e) {
				$data = $e->getData(true);

				self::assertSame(Releaser::STEP_DOCTOR, $data['_step']);
				self::assertSame($root . '/backups/v2.dump', $data['_restored']);
				self::assertFalse($data['_rolled_back']);
			}

			self::assertStringContainsString('db restore --file=' . $root . '/backups/v2.dump', (string) \file_get_contents($calls));
			self::assertSame(ReleaseLayout::releaseDir($root, 'v1'), \readlink(ReleaseLayout::currentLink($root)));
			self::assertSame(Releaser::STEP_DOCTOR, ReleaseLayout::record($root, 'v2')['failed_step'] ?? null);
		} finally {
			$host->run(\sprintf('rm -rf %1$s %2$s %2$s-*.tar.gz', \escapeshellarg($root), \escapeshellarg($tree)));
		}
	}

	/**
	 * Failing after the swap, the database is restored, then the previous release is put back, and
	 * the record of the release left says when and for which.
	 */
	public function testAFailureAfterGoingLiveRestoresThenRollsBack(): void
	{
		[$root, $tree, $calls] = self::fakeRoot();
		$host                  = new LocalHost();

		try {
			self::fakeRelease($root, $tree, 'v1')->run($host);

			try {
				self::fakeRelease($root, $tree, 'v2', 'http://127.0.0.1:1/health')->run($host);
				self::fail('The health check was to fail.');
			} catch (RuntimeException $e) {
				$data = $e->getData(true);

				self::assertSame('health', $data['_step']);
				self::assertSame('v1', $data['_rolled_back']);
				self::assertSame($root . '/backups/v2.dump', $data['_restored']);
			}

			self::assertStringContainsString('db restore --file=' . $root . '/backups/v2.dump', (string) \file_get_contents($calls));
			self::assertSame(ReleaseLayout::releaseDir($root, 'v1'), \readlink(ReleaseLayout::currentLink($root)));

			$record = ReleaseLayout::record($root, 'v2');

			self::assertSame('v1', $record['rolled_back_to'] ?? null);
			self::assertEqualsWithDelta(\time(), (int) ($record['rolled_back_at'] ?? 0), 60);
		} finally {
			$host->run(\sprintf('rm -rf %1$s %2$s %2$s-*.tar.gz', \escapeshellarg($root), \escapeshellarg($tree)));
		}
	}

	/**
	 * A rollback restores the backup of the earliest release it leaves that took one; it refuses where
	 * that backup is gone or cut short, where a release left predates backups, and where it would go
	 * forward; and restores nothing where no release left ran migrations.
	 */
	public function testTheBackupARollbackRestoresIsThatOfTheEarliestReleaseLeft(): void
	{
		$root = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'oz_restore_' . \bin2hex(\random_bytes(6));
		$host = new LocalHost();
		$file = ReleaseLayout::backupFile($root, 'v2');
		$make = static function (string $name, array $fields) use ($root): void {
			\mkdir(ReleaseLayout::releaseDir($root, $name), 0o775, true);
			\file_put_contents(
				ReleaseLayout::recordFile($root, $name),
				\json_encode(['source' => 'dist', 'made_at' => 1, ...$fields], \JSON_THROW_ON_ERROR)
			);
		};

		try {
			$make('v1', ['backup' => null]);
			$make('v2', ['backup' => $file]);
			$make('v3', ['backup' => null]);
			\mkdir(\dirname($file), 0o775, true);
			\file_put_contents($file, 'dump');
			\file_put_contents($file . '.done', '{}');

			$releaser = new Releaser($root, self::REPO);

			self::assertSame(['release' => 'v2', 'file' => $file], $releaser->backupToRestore('v3', 'v1', $host));
			self::assertNull($releaser->backupToRestore('v3', 'v2', $host), 'v3 ran no migrations');

			foreach ([['v1', 'v3'], ['v2', 'v2']] as [$from, $to]) {
				try {
					$releaser->backupToRestore($from, $to, $host);
					self::fail('Going forward, or nowhere, has no backup.');
				} catch (RuntimeException $e) {
					self::assertStringContainsString('--code-only', $e->getMessage());
				}
			}

			\unlink($file . '.done');

			try {
				$releaser->backupToRestore('v3', 'v1', $host);
				self::fail('A backup cut short is refused.');
			} catch (RuntimeException $e) {
				self::assertStringContainsString('missing or incomplete', $e->getMessage());
			}

			\file_put_contents(ReleaseLayout::recordFile($root, 'v3'), '{"source":"dist","made_at":1}');

			try {
				$releaser->backupToRestore('v3', 'v2', $host);
				self::fail('A release that predates backups is refused.');
			} catch (RuntimeException $e) {
				self::assertStringContainsString('predates database backups', $e->getMessage());
			}
		} finally {
			$host->run(\sprintf('rm -rf %s', \escapeshellarg($root)));
		}
	}

	/**
	 * The caller's command runs on the new release after its checks and right before the swap, with
	 * the release's PHP and `oz` for `{php}` and `{oz}`; failing, it stops the release as a failed
	 * migration does: the database is restored and `current` stays where it was.
	 */
	public function testACommandBeforeLiveRunsLastBeforeTheSwapAndStopsTheReleaseWhenItFails(): void
	{
		$releaser = new Releaser(self::ROOT, self::REPO, release: 'v9', php: '/usr/bin/php', before_live: '{php} {oz} design apply');
		$names    = self::stepNames($releaser);
		$at       = \array_search(Releaser::STEP_BEFORE_LIVE, $names, true);

		self::assertIsInt($at);
		self::assertSame(Releaser::STEP_DOCTOR, $names[\max(0, $at - 1)]);
		self::assertSame(Releaser::STEP_GO_LIVE, $names[$at + 1] ?? null);
		self::assertSame(
			"cd '/srv/app/releases/v9' && '/usr/bin/php' '/srv/app/releases/v9/vendor/bin/oz' design apply",
			self::commandsOf($releaser, Releaser::STEP_BEFORE_LIVE)[0]
		);
		self::assertNotContains(Releaser::STEP_BEFORE_LIVE, self::stepNames(new Releaser(self::ROOT, self::REPO)));

		[$root, $tree, $calls] = self::fakeRoot();
		$host                  = new LocalHost();

		try {
			self::fakeRelease($root, $tree, 'v1')->run($host);

			$tar = $tree . '-v2.tar.gz';
			$host->run(\sprintf('tar -czf %s -C %s .', \escapeshellarg($tar), \escapeshellarg($tree)));

			try {
				new Releaser($root, '', '', 'v2', php: \PHP_BINARY, archive: $tar, prebuilt: true, before_live: 'exit 3')
					->run($host);
				self::fail('The command before live was to fail the release.');
			} catch (RuntimeException $e) {
				$data = $e->getData(true);

				self::assertSame(Releaser::STEP_BEFORE_LIVE, $data['_step']);
				self::assertSame($root . '/backups/v2.dump', $data['_restored']);
				self::assertFalse($data['_rolled_back']);
			}

			self::assertStringContainsString('db restore --file=' . $root . '/backups/v2.dump', (string) \file_get_contents($calls));
			self::assertSame(ReleaseLayout::releaseDir($root, 'v1'), \readlink(ReleaseLayout::currentLink($root)));
			self::assertSame(Releaser::STEP_BEFORE_LIVE, ReleaseLayout::record($root, 'v2')['failed_step'] ?? null);
		} finally {
			$host->run(\sprintf('rm -rf %1$s %2$s %2$s-*.tar.gz', \escapeshellarg($root), \escapeshellarg($tree)));
		}
	}

	/**
	 * A rollback that fails stops at its first failed step and says so: before, every step was run
	 * whatever the one before it did, and the release was reported rolled back regardless.
	 */
	public function testAFailedRollbackIsReportedAsFailedNeverAsDone(): void
	{
		[$root, $tree] = self::fakeRoot();
		$host          = new LocalHost();
		// No such unit anywhere: the restart fails after the swap, and again in the rollback.
		$unit = 'oz-test-no-such-unit-' . \bin2hex(\random_bytes(3));

		try {
			self::fakeRelease($root, $tree, 'v1')->run($host);

			try {
				self::fakeRelease($root, $tree, 'v2', restart: [$unit])->run($host);
				self::fail('The restart was to fail.');
			} catch (RuntimeException $e) {
				$data = $e->getData(true);

				self::assertSame('restart', $data['_step']);
				self::assertFalse($data['_rolled_back'], 'a rollback that failed is not one');
				self::assertSame('restart', $data['_rollback_failed']['step'] ?? null);
				self::assertStringContainsString('THE ROLLBACK TO v1 FAILED at its step "restart"', $e->getMessage());
			}

			// The step before the failed one did run: `current` is back on v1.
			self::assertSame(ReleaseLayout::releaseDir($root, 'v1'), \readlink(ReleaseLayout::currentLink($root)));

			$record = ReleaseLayout::record($root, 'v2');

			self::assertNull($record['rolled_back_to'] ?? null);
			self::assertSame('restart', $record['rollback_failed']['step'] ?? null);
		} finally {
			$host->run(\sprintf('rm -rf %1$s %2$s %2$s-*.tar.gz', \escapeshellarg($root), \escapeshellarg($tree)));
		}
	}

	/**
	 * The health check asks again until the release answers, within its wait: workers just
	 * restarted answer late, and a good release was rolled back for one early refusal.
	 */
	public function testTheHealthCheckWaitsForALateAnswer(): void
	{
		[$root, $tree] = self::fakeRoot();
		$host          = new LocalHost();
		$up            = $root . '-up';

		try {
			self::fakeRelease($root, $tree, 'v1')->run($host);

			// The release "answers" two seconds after the swap: curl reads a file once it exists.
			\exec(\sprintf('(sleep 2; touch %s) > /dev/null 2>&1 &', \escapeshellarg($up)));

			$ran = self::fakeRelease($root, $tree, 'v2', 'file://' . $up, health_wait: 20)->run($host);

			self::assertContains(Releaser::STEP_HEALTH, $ran['steps']);
			self::assertSame(ReleaseLayout::releaseDir($root, 'v2'), \readlink(ReleaseLayout::currentLink($root)));

			// And it gives up once the wait is over.
			$from = \microtime(true);

			try {
				self::fakeRelease($root, $tree, 'v3', 'file://' . $root . '-never', health_wait: 3)->run($host);
				self::fail('The health check was to fail.');
			} catch (RuntimeException $e) {
				self::assertSame(Releaser::STEP_HEALTH, $e->getData(true)['_step']);
			}

			self::assertGreaterThanOrEqual(3.0, \microtime(true) - $from);
			self::assertSame(ReleaseLayout::releaseDir($root, 'v2'), \readlink(ReleaseLayout::currentLink($root)));
		} finally {
			$host->run(\sprintf(
				'rm -rf %1$s %1$s-up %2$s %2$s-*.tar.gz',
				\escapeshellarg($root),
				\escapeshellarg($tree)
			));
		}
	}

	public function testTheNextNumberedReleaseFollowsTheHighestNumber(): void
	{
		self::assertSame('v1', ReleaseLayout::nextNumbered([]));
		self::assertSame('v11', ReleaseLayout::nextNumbered(['v1', 'v10', 'v9']));
		self::assertNull(ReleaseLayout::nextNumbered(['v1', '20260101000000']), 'a release named otherwise');
		self::assertNull(ReleaseLayout::nextNumbered(['v01']));
	}

	/**
	 * Releases named `vN` keep their order past nine: as text, `v10` sorts before `v9`, and the
	 * prune would keep `v8` and the rollback go back to `v10`'s neighbour by name.
	 */
	public function testReleasesNamedByNumberAreOrderedByNumber(): void
	{
		[$root, $tree] = self::fakeRoot();
		$host          = new LocalHost();

		try {
			foreach (['v8', 'v9'] as $name) {
				\mkdir(ReleaseLayout::releaseDir($root, $name), 0o775, true);
			}

			\symlink(ReleaseLayout::releaseDir($root, 'v9'), ReleaseLayout::currentLink($root));

			self::fakeRelease($root, $tree, 'v10', keep: 2)->run($host);

			self::assertSame(['v9', 'v10'], ReleaseLayout::releases($root), 'the prune keeps the two newest');
			self::assertSame('v10', ReleaseLayout::currentRelease($root));
			self::assertSame('v9', ReleaseLayout::previousRelease($root));
		} finally {
			$host->run(\sprintf('rm -rf %1$s %2$s %2$s-*.tar.gz', \escapeshellarg($root), \escapeshellarg($tree)));
		}
	}

	/**
	 * A deploy root, the tree its releases are made of, and the file the tree's `oz` writes its calls
	 * to. The `oz` is a PHP script run by this PHP, as the release's `oz` is run by the host's (which
	 * also runs the release's own checks, such as the one refusing a release name used before): it
	 * makes a backup as `oz db backup` does (the dump and its record), and fails the doctor while
	 * `fail-doctor` is in the tree.
	 *
	 * @return array{string, string, string}
	 */
	private static function fakeRoot(): array
	{
		$root  = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'oz_backup_' . \bin2hex(\random_bytes(6));
		$tree  = $root . '-tree';
		$calls = $tree . '/calls';

		\mkdir($root, 0o775, true);
		\mkdir($tree . '/vendor/bin', 0o775, true);
		\touch($root . '/.env');
		\file_put_contents($tree . '/vendor/bin/oz', \sprintf(
			<<<'PHP'
				<?php
				$args = \array_slice($argv, 1);
				\file_put_contents(%1$s, \implode(' ', $args) . "\n", \FILE_APPEND);
				$what = ($args[0] ?? '') . ' ' . ($args[1] ?? '');
				if ('db backup' === $what) {
					$file = \substr($args[2] ?? '', \strlen('--file='));
					\file_put_contents($file, 'dump');
					\file_put_contents($file . '.done', '{}');
				}
				if ('doctor check' === $what && \file_exists(%2$s)) {
					exit(1);
				}
				exit(0);
				PHP,
			\var_export($calls, true),
			\var_export($tree . '/fail-doctor', true)
		));

		return [$root, $tree, $calls];
	}

	private static function fakeRelease(
		string $root,
		string $tree,
		string $name,
		?string $health = null,
		int $keep = 5,
		int $health_wait = 0,
		array $restart = [],
	): Releaser {
		$tar = $tree . '-' . $name . '.tar.gz';

		new LocalHost()->run(\sprintf('tar -czf %s -C %s .', \escapeshellarg($tar), \escapeshellarg($tree)));

		return new Releaser(
			$root,
			'',
			'',
			$name,
			keep: $keep,
			health_url: $health,
			restart: $restart,
			php: \PHP_BINARY,
			archive: $tar,
			prebuilt: true,
			note: 'Fast',
			health_wait: $health_wait,
		);
	}

	private static function mustRun(LocalHost $host, string $command): void
	{
		$output = '';

		self::assertSame(0, $host->run($command, $output), $command . "\n" . $output);
	}

	/**
	 * @return list<string>
	 */
	private static function stepNames(Releaser $releaser): array
	{
		return \array_map(static fn ($step): string => $step->name, $releaser->steps());
	}

	/**
	 * @return list<string>
	 */
	private static function commandsOf(Releaser $releaser, string $name): array
	{
		foreach ($releaser->steps() as $step) {
			if ($step->name === $name) {
				return $step->commands;
			}
		}

		self::fail(\sprintf('No step "%s".', $name));
	}
}
