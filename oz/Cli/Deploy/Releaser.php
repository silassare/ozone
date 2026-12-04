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

namespace OZONE\Core\Cli\Deploy;

use OZONE\Core\Cli\Process;
use OZONE\Core\Cli\Server\Interfaces\HostInterface;
use OZONE\Core\Cli\Server\LocalHost;
use OZONE\Core\Cli\Server\ProvisionStep;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Hooks\Events\DoctorCheckHook;

/**
 * Class Releaser.
 *
 * Builds the steps of `oz deploy run`: an atomic release.
 *
 * The order is the safety property, not an implementation detail. Everything that can fail happens
 * **before** the `current` symlink moves -- checkout, dependencies, ORM classes, migrations, the
 * doctor's checks on this server -- so a failure leaves the running release untouched and serving.
 * The swap itself is one `rename()`, then the workers restart and the release is health-checked; a
 * failed check moves the symlink back.
 *
 * Migrations are the one step a rollback cannot undo, which is why they run with a backup and why
 * `--skip-migrations` exists for a release that must not touch the schema.
 *
 * With `$maintenance`, the instance is under maintenance from just before the migrations until the
 * new release is live and restarted, the jobs paused: the release serving meanwhile answers 503
 * rather than run against a schema being changed under it. The maintenance file is in the shared
 * `data/`, so it is turned on from the new release and held by the live one; the live release must
 * therefore know maintenance, which {@see self::run()} checks before anything is created. A failure
 * in between leaves maintenance on, and says so: what failed may be the migration itself.
 */
final readonly class Releaser
{
	/**
	 * Seconds the dependency install is given: slow is normal there, and a cold install on a small
	 * server with a far mirror is slower than the bound a host carries by default.
	 */
	public const float DEPENDENCIES_TIMEOUT = 1800.0;

	/**
	 * Seconds a service restart is given: `systemctl restart` either returns or the unit is wedged,
	 * and waiting out a long bound tells an operator nothing a short one does not.
	 */
	public const float RESTART_TIMEOUT = 120.0;

	/**
	 * The migrations run under no time limit at all.
	 *
	 * It is the one step a rollback cannot undo, it writes a backup of the database first, and both
	 * take as long as the data does. Cutting it off is worse than any wait: what it leaves behind is
	 * a schema half migrated, which is what a bound sized for other work once produced. A network
	 * that has died ends it anyway, and that is the SSH client's business rather than a deadline's.
	 */
	public const float MIGRATIONS_TIMEOUT = 0.0;

	/**
	 * The step that turns maintenance on, and the one that turns it off.
	 */
	public const string STEP_MAINTENANCE_ON = 'maintenance-on';

	public const string STEP_MAINTENANCE_OFF = 'maintenance-off';

	/** The step checking the release on its server before it goes live. */
	public const string STEP_DOCTOR = 'doctor';

	/** How many of a failed command's last output lines its error carries: the reason, not the log. */
	public const int FAILED_OUTPUT_LINES = 30;

	/**
	 * @param string       $root       the deploy root, holding releases/, current, data/ and .ozone/
	 * @param string       $repository the git repository to check out
	 * @param string       $ref        the branch, tag or commit to deploy
	 * @param string       $release    the name of the release directory
	 * @param int          $keep       how many old releases to keep
	 * @param bool         $migrations whether to run pending migrations
	 * @param null|string  $health_url a URL that must answer 2xx after the swap
	 * @param list<string> $restart    systemd units to restart after the swap
	 * @param null|string  $php        the PHP command line of the host the release is made on;
	 *                                  this machine's by default ({@see Process::phpBinary()}), and
	 *                                  {@see Process::hostPhpBinary()} answers another host's
	 * @param string       $archive    a tar.gz archive to deploy instead of a repository
	 * @param bool         $maintenance whether to hold the instance under maintenance from the
	 *                                  migrations to the restart (`oz maintenance`)
	 * @param null|int     $retry_after the `Retry-After` of that maintenance, in seconds
	 */
	public function __construct(
		private string $root,
		private string $repository,
		private string $ref = 'main',
		private string $release = '',
		private int $keep = 5,
		private bool $migrations = true,
		private ?string $health_url = null,
		private array $restart = [],
		private ?string $php = null,
		private string $archive = '',
		private bool $maintenance = false,
		private ?int $retry_after = null,
	) {}

	/**
	 * The PHP command line the release's `oz` commands run with.
	 */
	public function php(): string
	{
		return $this->php ?? Process::phpBinary();
	}

	/**
	 * The release name this run uses.
	 */
	public function releaseName(): string
	{
		return '' === $this->release ? ReleaseLayout::releaseName() : $this->release;
	}

	/**
	 * The steps of the release, in order.
	 *
	 * @return list<ProvisionStep>
	 */
	public function steps(): array
	{
		$name    = $this->releaseName();
		$root    = \rtrim($this->root, DS);
		$release = ReleaseLayout::releaseDir($this->root, $name);
		$current = ReleaseLayout::currentLink($this->root);
		$oz      = $release . DS . 'vendor' . DS . 'bin' . DS . 'oz';
		$php     = \escapeshellarg($this->php());
		$steps   = [];

		$steps[] = new ProvisionStep(
			'prepare',
			'Create the deploy root, its releases directory and the shared state directories.',
			\array_merge(
				[\sprintf('mkdir -p %s', \escapeshellarg(ReleaseLayout::releasesDir($this->root)))],
				\array_map(
					static fn (string $dir): string => \sprintf(
						'mkdir -p %s',
						\escapeshellarg($root . DS . $dir)
					),
					ReleaseLayout::sharedDirs()
				)
			),
		);

		$steps[] = $this->checkoutStep($release);

		// The state lives beside the releases, so the release links to it: nothing inside a release
		// directory may hold state, or a deploy would orphan it. The same goes for `.env`, which is
		// not in the repository at all.
		$link_shared = [];

		foreach (\array_merge(ReleaseLayout::sharedDirs(), ReleaseLayout::sharedFiles()) as $shared) {
			$link_shared[] = \sprintf('rm -rf %s', \escapeshellarg($release . DS . $shared));
			$link_shared[] = \sprintf(
				'ln -s %s %s',
				\escapeshellarg($root . DS . $shared),
				\escapeshellarg($release . DS . $shared)
			);
		}

		$steps[] = new ProvisionStep(
			'link-shared',
			'Point the release at the shared data/, .ozone/ and .env.',
			$link_shared,
		);

		$steps[] = new ProvisionStep(
			'dependencies',
			'Install the dependencies, without the development ones.',
			[
				\sprintf(
					'cd %s && composer install --no-dev --no-interaction --no-progress --prefer-dist'
						. ' --optimize-autoloader',
					\escapeshellarg($release)
				),
			],
			timeout: self::DEPENDENCIES_TIMEOUT,
		);

		$steps[] = new ProvisionStep(
			'link-public',
			'Create this release\'s state directories and public files symlinks.',
			[\sprintf('cd %s && %s %s project link', \escapeshellarg($release), $php, \escapeshellarg($oz))],
		);

		$steps[] = new ProvisionStep(
			'orm',
			'Generate the ORM classes of OZone and of the plugins.',
			[
				\sprintf(
					'cd %s && %s %s db build --build-all --class-only',
					\escapeshellarg($release),
					$php,
					\escapeshellarg($oz)
				),
			],
		);

		if ($this->maintenance) {
			$maintenance_on = \sprintf(
				'cd %s && %s %s maintenance on --pause-jobs',
				\escapeshellarg($release),
				$php,
				\escapeshellarg($oz)
			);

			$steps[] = new ProvisionStep(
				self::STEP_MAINTENANCE_ON,
				'Hold every scope under maintenance and pause the jobs, until the new release is live.',
				[
					null === $this->retry_after
						? $maintenance_on
						: $maintenance_on . ' --retry-after=' . $this->retry_after,
				],
			);
		}

		if ($this->migrations) {
			$steps[] = new ProvisionStep(
				'migrations',
				'Apply the pending migrations, after backing the database up.',
				[
					\sprintf(
						'cd %s && %s %s migrations run',
						\escapeshellarg($release),
						$php,
						\escapeshellarg($oz)
					),
				],
				timeout: self::MIGRATIONS_TIMEOUT,
			);
		}

		// After the migrations, which change a setting the route tables are keyed by.
		$steps[] = new ProvisionStep(
			'build',
			'Compile what the requests would compile at first use (`oz project build`).',
			[
				\sprintf(
					'cd %s && %s %s project build --skip-orm',
					\escapeshellarg($release),
					$php,
					\escapeshellarg($oz)
				),
			],
		);

		// What the release is checked for on the server it serves from, before it serves: what a CI
		// machine cannot answer -- a program the project runs that this server lacks, a `.env` that is
		// not this one's -- stops it here with the live release untouched. Every plugin's checks
		// with it ({@see DoctorCheckHook}). After the build, which the doctor reads.
		$steps[] = new ProvisionStep(
			self::STEP_DOCTOR,
			'Check the release on this server (`oz doctor check`): a failed check stops it before it serves.',
			[\sprintf('cd %s && %s %s doctor check', \escapeshellarg($release), $php, \escapeshellarg($oz))],
		);

		// Everything that can fail has run. The swap is one atomic rename: `ln -sfn` on a temporary
		// link then `mv -T`, because `ln -sfn` onto an existing symlink is not atomic everywhere.
		$steps[] = new ProvisionStep(
			'go-live',
			\sprintf('Point %s at the new release.', ReleaseLayout::CURRENT),
			[
				\sprintf('ln -sfn %s %s', \escapeshellarg($release), \escapeshellarg($current . '.new')),
				\sprintf('mv -T %s %s', \escapeshellarg($current . '.new'), \escapeshellarg($current)),
			],
		);

		if (!empty($this->restart)) {
			$steps[] = new ProvisionStep(
				'restart',
				'Restart the services, so they run the new release.',
				\array_map(
					static fn (string $unit): string => \sprintf('systemctl restart %s', \escapeshellarg($unit)),
					$this->restart
				),
				timeout: self::RESTART_TIMEOUT,
			);
		}

		// Before the health check, which has to reach the release as anyone does.
		if ($this->maintenance) {
			$steps[] = new ProvisionStep(
				self::STEP_MAINTENANCE_OFF,
				'End the maintenance: the new release serves, and the jobs run again.',
				[
					\sprintf(
						'cd %s && %s %s maintenance off',
						\escapeshellarg($release),
						$php,
						\escapeshellarg($oz)
					),
				],
			);
		}

		if (null !== $this->health_url) {
			$steps[] = new ProvisionStep(
				'health',
				\sprintf('Check that %s answers.', $this->health_url),
				[
					\sprintf(
						'curl -fsS --max-time 30 -o /dev/null %s',
						\escapeshellarg($this->health_url)
					),
				],
			);
		}

		$steps[] = new ProvisionStep(
			'prune',
			\sprintf('Remove the releases older than the last %d.', $this->keep),
			[$this->pruneCommand()],
		);

		return $steps;
	}

	/**
	 * Rolls `current` back to a release, and restarts the services.
	 *
	 * @param string $to the release to go back to
	 *
	 * @return list<ProvisionStep>
	 */
	public function rollbackSteps(string $to, ?HostInterface $host = null): array
	{
		$release = ReleaseLayout::releaseDir($this->root, $to);
		$current = ReleaseLayout::currentLink($this->root);

		if (!($host ?? new LocalHost())->isDir($release)) {
			throw new RuntimeException(\sprintf('No such release: "%s".', $to));
		}

		$steps = [
			new ProvisionStep(
				'rollback',
				\sprintf('Point %s back at %s.', ReleaseLayout::CURRENT, $to),
				[
					\sprintf('ln -sfn %s %s', \escapeshellarg($release), \escapeshellarg($current . '.new')),
					\sprintf('mv -T %s %s', \escapeshellarg($current . '.new'), \escapeshellarg($current)),
				],
			),
		];

		if (!empty($this->restart)) {
			$steps[] = new ProvisionStep(
				'restart',
				'Restart the services on the previous release.',
				\array_map(
					static fn (string $unit): string => \sprintf('systemctl restart %s', \escapeshellarg($unit)),
					$this->restart
				),
				timeout: self::RESTART_TIMEOUT,
			);
		}

		// A rollback does not undo a migration: the schema of the release being restored has to
		// still accept the data. That is a decision, not something to do silently.
		return $steps;
	}

	/**
	 * Runs the steps, rolling `current` back when one fails after the swap.
	 *
	 * @return list<string> the names of the steps that ran
	 */
	public function run(HostInterface $host, ?callable $on_step = null): array
	{
		// Checked before anything is created: a release whose `.env` is missing cannot boot, and
		// failing here is a great deal clearer than failing inside the first `oz` command.
		$missing = ReleaseLayout::missingSharedFiles($this->root, $host);

		if (!empty($missing) && $host->isDir($this->root)) {
			throw new RuntimeException(\sprintf(
				'The deploy root %s is missing %s. It is not in the repository (it holds the app'
					. ' secret and the database password): put it there once, and every release will'
					. ' be linked to it.',
				$this->root,
				\implode(', ', $missing)
			));
		}

		$previous = ReleaseLayout::currentRelease($this->root, $host);
		$live     = false;
		$held     = false;
		$ran      = [];

		if ($this->maintenance && null !== $previous) {
			$this->assertLiveReleaseKnowsMaintenance($host, $previous);
		}

		foreach ($this->steps() as $step) {
			null !== $on_step && $on_step($step, 'running');

			foreach ($step->commands as $command) {
				$output = '';

				if (0 !== $host->run($command, $output)) {
					// Before the swap nothing is serving the new release, so failing here changes
					// nothing. After it, the release is live and broken: put the old one back.
					if ($live && null !== $previous) {
						null !== $on_step && $on_step($step, 'rolling-back');

						foreach ($this->rollbackSteps($previous, $host) as $back) {
							foreach ($back->commands as $back_command) {
								$host->run($back_command);
							}
						}
					}

					throw new RuntimeException(\sprintf(
						'Deploy step "%s" failed on: %s%s%s',
						$step->name,
						$command,
						self::tailOf($output),
						$held ? \PHP_EOL . 'MAINTENANCE IS STILL ON: the database may be half migrated. Check'
							. ' the live release, then run "oz maintenance off" in it.' : ''
					), [
						'_step'        => $step->name,
						'_command'     => $command,
						'_output'      => \substr($output, -2000),
						'_rolled_back' => $live && null !== $previous ? $previous : false,
						'_maintenance' => $held,
					]);
				}
			}

			$ran[] = $step->name;

			null !== $on_step && $on_step($step, 'done');

			if ('go-live' === $step->name) {
				$live = true;
			} elseif (self::STEP_MAINTENANCE_ON === $step->name) {
				$held = true;
			} elseif (self::STEP_MAINTENANCE_OFF === $step->name) {
				$held = false;
			}
		}

		return $ran;
	}

	/**
	 * Refuses a maintenance the live release would not hold.
	 *
	 * The maintenance is turned on from the new release, but it is the live one that serves while
	 * the migrations run: an OZone that predates maintenance mode would go on serving, and the
	 * deploy would only look held. Asked of the live release itself, as `oz maintenance status`,
	 * which such an OZone answers as an unknown command.
	 *
	 * @throws RuntimeException when the live release cannot answer it
	 */
	private function assertLiveReleaseKnowsMaintenance(HostInterface $host, string $live): void
	{
		$dir    = ReleaseLayout::releaseDir($this->root, $live);
		$output = '';
		$status = \sprintf(
			'cd %s && %s %s maintenance status',
			\escapeshellarg($dir),
			\escapeshellarg($this->php()),
			\escapeshellarg($dir . DS . 'vendor' . DS . 'bin' . DS . 'oz')
		);

		if (0 !== $host->run($status, $output)) {
			throw new RuntimeException(\sprintf(
				'--maintenance refused: the live release "%s" cannot hold a maintenance (its OZone predates'
					. ' maintenance mode, or "oz maintenance status" fails in it), so it would go on serving'
					. ' while the migrations run. Nothing was changed. Deploy once without --maintenance to'
					. ' put an OZone that knows it live. It answered: %s',
				$live,
				\trim(\substr($output, -500))
			), ['_release' => $live, '_output' => \substr($output, -2000)]);
		}
	}

	/**
	 * Puts the code of the release in place, from exactly one source.
	 *
	 * - A git repository (`$repository`): a URL, a path, or a bundle file (`git bundle create`), which
	 *   carries the commits without a server to fetch them from. The ref is fetched, then checked out:
	 *   a branch, a tag or a full commit hash (`git clone --branch` takes no commit).
	 * - A tar archive (`$archive`, gzipped): the project at its root, as `git archive` writes it.
	 *
	 * The git directory is given explicitly rather than entered, so a relative source resolves from the
	 * working directory, as it did for `git clone`.
	 */
	private function checkoutStep(string $release): ProvisionStep
	{
		$has_repository = '' !== $this->repository;
		$has_archive    = '' !== $this->archive;

		if ($has_repository === $has_archive) {
			throw new RuntimeException('A release needs exactly one source: a git repository or a tar archive.');
		}

		if ($has_archive) {
			return new ProvisionStep(
				'checkout',
				\sprintf('Unpack %s.', $this->archive),
				[
					\sprintf('mkdir -p %s', \escapeshellarg($release)),
					\sprintf('tar -xzf %s -C %s', \escapeshellarg($this->archive), \escapeshellarg($release)),
				],
			);
		}

		$git = \sprintf(
			'git --git-dir=%s --work-tree=%s',
			\escapeshellarg($release . DS . '.git'),
			\escapeshellarg($release)
		);

		return new ProvisionStep(
			'checkout',
			\sprintf('Check out %s at %s.', $this->repository, $this->ref),
			[
				\sprintf('git init --quiet %s', \escapeshellarg($release)),
				\sprintf(
					'%s fetch --quiet --depth 1 %s %s',
					$git,
					\escapeshellarg($this->repository),
					\escapeshellarg($this->ref)
				),
				\sprintf('%s checkout --quiet FETCH_HEAD', $git),
			],
		);
	}

	/**
	 * Deletes the releases beyond the last `$keep`, and never the live one.
	 */
	private function pruneCommand(): string
	{
		$dir = ReleaseLayout::releasesDir($this->root);

		// `ls -1` sorted, all but the newest $keep, and never what `current` resolves to.
		return \sprintf(
			'cd %s && ls -1 | sort | head -n -%d | while read -r old; do '
				. '[ "$(readlink -f %s)" = "$(readlink -f "$old")" ] || rm -rf -- "$old"; done',
			\escapeshellarg($dir),
			\max(1, $this->keep),
			\escapeshellarg(ReleaseLayout::currentLink($this->root))
		);
	}

	/**
	 * The last lines of what a failed command printed, introduced, or nothing where it printed
	 * nothing: what says why it failed, such as the check the doctor refused a release on.
	 */
	private static function tailOf(string $output): string
	{
		$lines = \explode("\n", \rtrim(\str_replace("\r\n", "\n", $output)));

		if ([''] === $lines) {
			return '';
		}

		return \PHP_EOL . 'Its output ended with:' . \PHP_EOL
			. \implode(\PHP_EOL, \array_slice($lines, -self::FAILED_OUTPUT_LINES));
	}
}
