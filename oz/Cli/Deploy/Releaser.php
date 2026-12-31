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

use OZONE\Core\App\InstanceLayout;
use OZONE\Core\Cli\Db\NativeDump;
use OZONE\Core\Cli\Process;
use OZONE\Core\Cli\Server\Interfaces\HostInterface;
use OZONE\Core\Cli\Server\LocalHost;
use OZONE\Core\Cli\Server\ProvisionStep;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Hooks\Events\DoctorCheckHook;
use SensitiveParameter;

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
 * A release is one directory under `releases/`, its code from exactly one source: a git repository, a
 * tar archive of the project as `git archive` writes it, whose dependencies the release installs, or a
 * prebuilt archive (`oz deploy run --dist`) whose tree carries them already, and is taken as it is.
 * The OZone project may sit in a directory of it ({@see self::$project}) where the tree holds more
 * than the project: the shared state is linked there, and every `oz` command runs there.
 *
 * The `.env` is the deploy root's, linked into every release, unless the release is given its own
 * ({@see self::$env}): it is then written into the release, readable by its owner alone (and a group
 * when one is named), so a release and its settings go live, and are rolled back, together -- a new
 * `.env` written beside the releases would be read at once by the release still serving.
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
	 * Seconds the health check keeps asking before the release is taken for broken: workers just
	 * restarted answer late, or not at all for a moment, and a good release rolled back for that is
	 * a deploy lost for nothing.
	 */
	public const int HEALTH_WAIT = 60;

	/** Seconds between two health checks, and the most one of them waits for its answer. */
	public const int HEALTH_INTERVAL = 2;

	public const int HEALTH_REQUEST_TIMEOUT = 10;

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

	/** The step writing where the release came from ({@see ReleaseLayout::record()}). */
	public const string STEP_RECORD = 'record';

	/** The step making the release's tree readable by the web server, and writable by its owner alone. */
	public const string STEP_PERMISSIONS = 'permissions';

	/** The step writing the release's own `.env`. */
	public const string STEP_ENV = 'env';

	/** The step asking the health URL, after the swap. */
	public const string STEP_HEALTH = 'health';

	/** The step after which the release serves. */
	public const string STEP_GO_LIVE = 'go-live';

	/**
	 * The step backing the database up before the migrations, into the deploy root's
	 * {@see ReleaseLayout::BACKUPS}: what a rollback of the release restores.
	 */
	public const string STEP_BACKUP = 'backup';

	/** The step applying the pending migrations. */
	public const string STEP_MIGRATIONS = 'migrations';

	/**
	 * The step running the caller's own command on the new release ({@see self::__construct()}'s
	 * `$before_live`): after the doctor, right before the swap.
	 */
	public const string STEP_BEFORE_LIVE = 'before-live';

	/** The step a rollback restores the database in, from the backup of the release it leaves. */
	public const string STEP_RESTORE = 'restore-db';

	/**
	 * The step removing the oldest releases: housekeeping, run once the release serves, whose
	 * failure is reported and never undoes a release that went live.
	 */
	public const string STEP_PRUNE = 'prune';

	/** Where a release's code came from, as its record says. */
	public const string SOURCE_REPOSITORY = 'repository';

	public const string SOURCE_ARCHIVE = 'archive';

	public const string SOURCE_DIST = 'dist';

	/**
	 * How a release installs its dependencies, in the project's directory: what a tree given as
	 * prebuilt must have had run already.
	 */
	public const array DEPENDENCIES_COMMAND = [
		'composer',
		'install',
		'--no-dev',
		'--no-interaction',
		'--no-progress',
		'--prefer-dist',
		'--optimize-autoloader',
	];

	/** A full commit hash, SHA-1 or SHA-256. */
	public const string COMMIT_PATTERN = '~^(?:[0-9a-f]{40}|[0-9a-f]{64})$~';

	/** A group name, as `chgrp` takes one. */
	public const string GROUP_PATTERN = '~^[A-Za-z_][A-Za-z0-9_.-]{0,31}$~';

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
	 * @param int          $health_wait seconds that URL is asked again before the release is rolled
	 *                                  back ({@see self::HEALTH_WAIT})
	 * @param list<string> $restart    systemd units to restart after the swap
	 * @param null|string  $php        the PHP command line of the host the release is made on;
	 *                                  this machine's by default ({@see Process::phpBinary()}), and
	 *                                  {@see Process::hostPhpBinary()} answers another host's
	 * @param string       $archive    a tar.gz archive to deploy instead of a repository
	 * @param bool         $maintenance whether to hold the instance under maintenance from the
	 *                                  migrations to the restart (`oz maintenance`)
	 * @param null|int     $retry_after the `Retry-After` of that maintenance, in seconds
	 * @param bool         $prebuilt   whether the archive carries its dependencies installed, so the
	 *                                  release installs none and is taken as built (`--dist`)
	 * @param string       $project    the directory of the OZone project inside the release, relative;
	 *                                  the release itself when empty
	 * @param null|string  $env        the release's own `.env`, written into it instead of linking the
	 *                                  deploy root's; never put in a command, nor in an error
	 * @param string       $env_group  the group that may read that `.env` (`0640`); its owner alone
	 *                                  (`0600`) when empty
	 * @param string       $note       what the release is, in the operator's words, kept in its record
	 * @param string       $before_live a shell command run in the release's project directory after
	 *                                  the doctor and before the swap ({@see self::STEP_BEFORE_LIVE});
	 *                                  `{php}` and `{oz}` in it are the release's PHP and `oz`, quoted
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
		private bool $prebuilt = false,
		private string $project = '',
		#[SensitiveParameter]
		private ?string $env = null,
		private string $env_group = '',
		private string $note = '',
		private string $before_live = '',
		private int $health_wait = self::HEALTH_WAIT,
	) {
		if ('' !== $project && !self::isProjectDir($project)) {
			throw new RuntimeException(\sprintf(
				'The project directory "%s" is not a relative path inside the release.',
				$project
			));
		}

		if ('' !== $env_group && 1 !== \preg_match(self::GROUP_PATTERN, $env_group)) {
			throw new RuntimeException(\sprintf('"%s" is not a group name.', $env_group));
		}

		if ($prebuilt && '' === $archive) {
			throw new RuntimeException('A prebuilt release is an archive: give the archive it is in.');
		}
	}

	/**
	 * Whether a path names a directory inside a release: relative, plain names, no `..`.
	 */
	public static function isProjectDir(string $path): bool
	{
		return 1 === \preg_match('~^[A-Za-z0-9_][A-Za-z0-9_.-]*(?:/[A-Za-z0-9_][A-Za-z0-9_.-]*)*$~', $path);
	}

	/**
	 * Where the release's code came from: one of the `SOURCE_*` constants.
	 */
	public function source(): string
	{
		return match (true) {
			'' === $this->archive => self::SOURCE_REPOSITORY,
			$this->prebuilt       => self::SOURCE_DIST,
			default               => self::SOURCE_ARCHIVE,
		};
	}

	/**
	 * The directory of the OZone project in a release.
	 */
	public function projectDir(string $release): string
	{
		return ReleaseLayout::projectDir($release, $this->project);
	}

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
	 * The database backup this release takes before its migrations, or null when it runs none.
	 */
	public function backupFile(): ?string
	{
		return $this->migrations ? ReleaseLayout::backupFile($this->root, $this->releaseName()) : null;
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
		$project = $this->projectDir($release);
		$current = ReleaseLayout::currentLink($this->root);
		$oz      = $project . DS . 'vendor' . DS . 'bin' . DS . 'oz';
		$php     = \escapeshellarg($this->php());
		$steps   = [];

		$steps[] = new ProvisionStep(
			'prepare',
			'Create the deploy root, its releases and backups directories and the shared state directories,'
				. ' let the web server pass through the deploy root and its releases directory, and refuse a'
				. ' release name used before.',
			\array_merge(
				[
					\sprintf('mkdir -p %s', \escapeshellarg(ReleaseLayout::releasesDir($this->root))),
					\sprintf('mkdir -p %s', \escapeshellarg($root . DS . ReleaseLayout::BACKUPS)),
					// Created under the deploying user's umask, 077 on a hardened server: the web server
					// could then reach no file of any release, and answered 403 for every one. Passing
					// through is all it is given, never a listing; a directory that has it is left alone,
					// so a root someone else owns and already opened is no failure.
					\sprintf(
						'find %s %s -maxdepth 0 ! -perm -011 -exec chmod go+x {} +',
						\escapeshellarg($root),
						\escapeshellarg(ReleaseLayout::releasesDir($this->root))
					),
				],
				\array_map(
					static fn (string $dir): string => \sprintf(
						'mkdir -p %s',
						\escapeshellarg($root . DS . $dir)
					),
					ReleaseLayout::sharedDirs()
				),
				[$this->freshNameCommand($name)],
			),
		);

		$steps[] = $this->checkoutStep($release);
		$steps[] = $this->recordStep($release, $name);

		// A tree carries the modes of the umask it was written under: the deploying user's for a
		// checkout or an archive, the building machine's for a prebuilt tree. Under 077, which a
		// hardened server sets, every file is unreadable to the web server, and each one a 403. What
		// is written is the project's code, readable by anyone a default umask lets read it, and
		// writable by no one else. Before the release's own `.env` is written, which keeps its mode.
		$steps[] = new ProvisionStep(
			self::STEP_PERMISSIONS,
			'Make the release\'s tree readable by the web server, and writable by its owner alone.',
			[\sprintf('chmod -R u+rwX,go+rX,go-w %s', \escapeshellarg($release))],
		);

		// The state lives beside the releases, so the release links to it: nothing inside a release
		// directory may hold state, or a deploy would orphan it. The same goes for `.env`, which is
		// not in the repository at all -- unless the release is given its own, written next.
		$link_shared = [];
		$linked      = [];

		foreach (\array_merge(ReleaseLayout::sharedDirs(), ReleaseLayout::sharedFiles()) as $shared) {
			$link_shared[] = \sprintf('rm -rf %s', \escapeshellarg($project . DS . $shared));

			if (null !== $this->env && \in_array($shared, ReleaseLayout::sharedFiles(), true)) {
				continue;
			}

			$linked[]      = $shared;
			$link_shared[] = \sprintf(
				'ln -s %s %s',
				\escapeshellarg($root . DS . $shared),
				\escapeshellarg($project . DS . $shared)
			);
		}

		$steps[] = new ProvisionStep(
			'link-shared',
			\sprintf('Point the release at the shared %s.', \implode(', ', $linked)),
			$link_shared,
		);

		if (null !== $this->env) {
			$env_file = $project . DS . '.env';

			// The content goes through the host's own secret writer, never through a command line:
			// what is listed here is only what follows it.
			$steps[] = new ProvisionStep(
				self::STEP_ENV,
				'' === $this->env_group
					? 'Write the release\'s own .env, readable by its owner alone.'
					: \sprintf(
						'Write the release\'s own .env, readable by its owner and the group %s.',
						$this->env_group
					),
				'' === $this->env_group ? [] : [
					\sprintf('chgrp %s %s', \escapeshellarg($this->env_group), \escapeshellarg($env_file)),
					\sprintf('chmod 640 %s', \escapeshellarg($env_file)),
				],
			);
		}

		if (!$this->prebuilt) {
			$steps[] = new ProvisionStep(
				'dependencies',
				'Install the dependencies, without the development ones.',
				[
					\sprintf(
						'cd %s && %s',
						\escapeshellarg($project),
						// Words of this class, none of which a shell reads apart.
						\implode(' ', self::DEPENDENCIES_COMMAND)
					),
				],
				timeout: self::DEPENDENCIES_TIMEOUT,
			);
		}

		$steps[] = new ProvisionStep(
			'link-public',
			'Create this release\'s state directories and public files symlinks.',
			[\sprintf('cd %s && %s %s project link', \escapeshellarg($project), $php, \escapeshellarg($oz))],
		);

		// What the steps up to the migrations run with, the migrations themselves included: classes of
		// the schema the database is at, which is not yet the one this release brings.
		$steps[] = new ProvisionStep(
			'orm',
			'Generate the ORM classes the migrations run with.',
			[
				\sprintf(
					'cd %s && %s %s db build --build-all --class-only',
					\escapeshellarg($project),
					$php,
					\escapeshellarg($oz)
				),
			],
		);

		if ($this->maintenance) {
			$maintenance_on = \sprintf(
				'cd %s && %s %s maintenance on --pause-jobs',
				\escapeshellarg($project),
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
			// After the maintenance is on, so nothing is written between the backup and the migrations
			// that a restore would lose; kept beside the releases, where a rollback finds it.
			$steps[] = new ProvisionStep(
				self::STEP_BACKUP,
				'Back the database up, so a rollback of this release can restore it.',
				[
					\sprintf(
						'cd %s && %s %s db backup --file=%s',
						\escapeshellarg($project),
						$php,
						\escapeshellarg($oz),
						\escapeshellarg((string) $this->backupFile())
					),
				],
				timeout: self::MIGRATIONS_TIMEOUT,
			);

			$steps[] = new ProvisionStep(
				self::STEP_MIGRATIONS,
				'Apply the pending migrations.',
				[
					\sprintf(
						'cd %s && %s %s migrations run --skip-backup',
						\escapeshellarg($project),
						$php,
						\escapeshellarg($oz)
					),
				],
				timeout: self::MIGRATIONS_TIMEOUT,
			);
		}

		// After the migrations, which change a setting the route tables are keyed by, and the schema
		// the ORM classes are generated from: those of the first generation know neither a table nor a
		// column the migrations have just added. Without migrations they are still the right ones.
		$steps[] = new ProvisionStep(
			'build',
			$this->migrations
				? 'Generate the ORM classes of the migrated schema, and compile what the requests would compile'
					. ' at first use (`oz project build`).'
				: 'Compile what the requests would compile at first use (`oz project build`).',
			[
				\sprintf(
					'cd %s && %s %s project build%s',
					\escapeshellarg($project),
					$php,
					\escapeshellarg($oz),
					$this->migrations ? '' : ' --skip-orm'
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
			[\sprintf('cd %s && %s %s doctor check', \escapeshellarg($project), $php, \escapeshellarg($oz))],
		);

		// The caller's own work on the new release, last before it serves: what it writes is there
		// from the first request, and its failure stops the release like a failed migration.
		if ('' !== $this->before_live) {
			$steps[] = new ProvisionStep(
				self::STEP_BEFORE_LIVE,
				'Run the caller\'s own command on the new release, before it serves.',
				[
					\sprintf(
						'cd %s && %s',
						\escapeshellarg($project),
						\str_replace(['{php}', '{oz}'], [$php, \escapeshellarg($oz)], $this->before_live)
					),
				],
				timeout: self::MIGRATIONS_TIMEOUT,
			);
		}

		// Everything that can fail has run. The swap is one atomic rename: `ln -sfn` on a temporary
		// link then `mv -T`, because `ln -sfn` onto an existing symlink is not atomic everywhere.
		$steps[] = new ProvisionStep(
			self::STEP_GO_LIVE,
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
						\escapeshellarg($project),
						$php,
						\escapeshellarg($oz)
					),
				],
			);
		}

		if (null !== $this->health_url) {
			$wait = \max(0, $this->health_wait);

			// Asked again until it answers or the wait is over: the status is the last answer's.
			$steps[] = new ProvisionStep(
				self::STEP_HEALTH,
				\sprintf('Check that %s answers, asking for up to %d s.', $this->health_url, $wait),
				[
					\sprintf(
						'end=$(( $(date +%%s) + %1$d )); until curl -fsS --max-time %2$d -o /dev/null %3$s; do'
							. ' [ "$(date +%%s)" -ge "$end" ] && exit 1; sleep %4$d; done',
						$wait,
						self::HEALTH_REQUEST_TIMEOUT,
						\escapeshellarg($this->health_url),
						self::HEALTH_INTERVAL
					),
				],
				timeout: (float) ($wait + self::HEALTH_REQUEST_TIMEOUT + self::HEALTH_INTERVAL + 30),
			);
		}

		$steps[] = new ProvisionStep(
			self::STEP_PRUNE,
			\sprintf(
				'Remove the releases older than the last %d with their build output, and the backups of the'
					. ' releases removed.',
				$this->keep
			),
			[$this->pruneCommand(), $this->pruneBackupsCommand()],
		);

		return $steps;
	}

	/**
	 * Rolls `current` back to a release, and restarts the services; first restoring the database
	 * from a backup when one is given ({@see self::backupToRestore()}).
	 *
	 * @param string                                       $to      the release to go back to
	 * @param null|array{release: string, file: string} $restore the backup to restore, and the
	 *                                                              release whose `oz` restores it
	 *
	 * @return list<ProvisionStep>
	 */
	public function rollbackSteps(string $to, ?HostInterface $host = null, ?array $restore = null): array
	{
		$host ??= new LocalHost();
		$release = ReleaseLayout::releaseDir($this->root, $to);
		$current = ReleaseLayout::currentLink($this->root);

		if (!$host->isDir($release)) {
			throw new RuntimeException(\sprintf('No such release: "%s".', $to));
		}

		$steps = [];

		if (null !== $restore) {
			$steps[] = $this->restoreStep($restore['release'], $restore['file'], $host);
		}

		$steps[] = new ProvisionStep(
			'rollback',
			\sprintf('Point %s back at %s.', ReleaseLayout::CURRENT, $to),
			[
				\sprintf('ln -sfn %s %s', \escapeshellarg($release), \escapeshellarg($current . '.new')),
				\sprintf('mv -T %s %s', \escapeshellarg($current . '.new'), \escapeshellarg($current)),
			],
		);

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

		return $steps;
	}

	/**
	 * The backup a rollback from one release to an earlier one restores: that of the earliest
	 * release left behind that took one, so the database is put back as it was before that
	 * release's migrations. Null when none of the releases left ran migrations: the database is
	 * already one the release gone back to reads.
	 *
	 * @param string $from the live release
	 * @param string $to   the release gone back to
	 *
	 * @return null|array{release: string, file: string}
	 *
	 * @throws RuntimeException when a release left does not say whether it changed the database (it
	 *                          predates backups), its backup is gone or incomplete, or `$to` is
	 *                          not before `$from`: each refused, saying `--code-only` moves the code alone
	 */
	public function backupToRestore(string $from, string $to, HostInterface $host): ?array
	{
		$releases = ReleaseLayout::releases($this->root, $host);
		$at_from  = \array_search($from, $releases, true);
		$at_to    = \array_search($to, $releases, true);

		if (false === $at_from || false === $at_to || $at_to >= $at_from) {
			throw new RuntimeException(\sprintf(
				'"%s" is not a release before the live one, "%s": the database has no backup to go forward'
					. ' to. Pass --code-only to move the code alone.',
				$to,
				$from
			));
		}

		foreach (\array_slice($releases, $at_to + 1, $at_from - $at_to) as $left) {
			$record = ReleaseLayout::record($this->root, $left, $host);

			if (null === $record || false === $record['backup']) {
				throw new RuntimeException(\sprintf(
					'The release "%s" predates database backups: nothing says what its migrations changed,'
						. ' so the database cannot be put back. Pass --code-only to move the code alone,'
						. ' and the schema stays as it is.',
					$left
				));
			}

			if (null === $record['backup']) {
				continue;
			}

			$file = $record['backup'];

			if (!$host->exists($file) || !$host->exists($file . NativeDump::MARKER_SUFFIX)) {
				throw new RuntimeException(\sprintf(
					'The database backup of the release "%s" (%s) is missing or incomplete, so the database'
						. ' cannot be put back as it was before its migrations. Pass --code-only to move the'
						. ' code alone, and the schema stays as it is.',
					$left,
					$file
				));
			}

			return ['release' => $left, 'file' => $file];
		}

		return null;
	}

	/**
	 * Runs the steps.
	 *
	 * Once the database was backed up, a step that fails restores it, so the live release never
	 * runs on a schema it was not written for: before the swap the old release is still serving
	 * and gets its database back; after it, the database is restored, then `current` is pointed
	 * back at the previous release. The prune alone is reported and leaves the release live
	 * ({@see self::STEP_PRUNE}).
	 *
	 * The run is timed step by step and logged into the deploy root's logs, and the release's record
	 * is completed with both, whether it went live or not.
	 *
	 * `$on_step` is told `(step, state, info)`: `running`, then `done` (info: `duration`) or
	 * `failed` (info: `duration`, `output`); `restoring` and `restored` (info: `file`, and
	 * `output` when the restore failed) around a restore; `rolling-back`, then `rolled-back` (info:
	 * `to`).
	 *
	 * @return array{
	 *     steps: list<string>,
	 *     timings: list<array{name: string, duration: float}>,
	 *     duration: float,
	 *     log: string,
	 *     backup: null|string,
	 *     warnings: list<array{step: string, command: string, output: string}>
	 * } the names of the steps that ran and their durations, and what failed without undoing the release
	 */
	public function run(HostInterface $host, ?callable $on_step = null): array
	{
		// Checked before anything is created: a release whose `.env` is missing cannot boot, and
		// failing here is a great deal clearer than failing inside the first `oz` command.
		// A release given its own `.env` links none.
		$missing = null === $this->env ? ReleaseLayout::missingSharedFiles($this->root, $host) : [];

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
		$backed   = false;
		$ran      = [];
		$timings  = [];
		$log      = [];
		$started  = \microtime(true);
		$notify   = static function (ProvisionStep $step, string $state, array $info = []) use ($on_step): void {
			null !== $on_step && $on_step($step, $state, $info);
		};

		if ($this->maintenance && null !== $previous) {
			$this->assertLiveReleaseKnowsMaintenance($host, $previous);
		}

		$name     = $this->releaseName();
		$project  = $this->projectDir(ReleaseLayout::releaseDir($this->root, $name));
		$warnings = [];

		foreach ($this->steps() as $step) {
			$notify($step, 'running');
			$log[]     = \sprintf('> %s: %s', $step->name, $step->reason);
			$step_from = \microtime(true);

			if (self::STEP_ENV === $step->name && null !== $this->env) {
				$this->writeEnv($host, $project);
			}

			foreach ($step->commands as $command) {
				$output = '';
				$log[]  = '$ ' . $command;
				$code   = $host->run($command, $output);

				if ('' !== \trim($output)) {
					$log[] = \rtrim($output);
				}

				if (0 === $code) {
					continue;
				}

				$duration = \round(\microtime(true) - $step_from, 3);
				$tail     = \substr($output, -2000);

				// The release serves, and keeping one old release too many is no reason to take it
				// down: said, and the rest of the step left for the next deploy.
				if ($live && self::STEP_PRUNE === $step->name) {
					$warnings[] = ['step' => $step->name, 'command' => $command, 'output' => $tail];
					$timings[]  = ['name' => $step->name, 'duration' => $duration];
					$log[]      = \sprintf('! %s failed (exit %d), the release stays live', $step->name, $code);

					$notify($step, 'failed', ['duration' => $duration, 'output' => $tail]);

					continue 2;
				}

				$timings[] = ['name' => $step->name, 'duration' => $duration];
				$log[]     = \sprintf('! %s failed (exit %d) after %.3f s', $step->name, $code, $duration);

				$notify($step, 'failed', ['duration' => $duration, 'output' => $tail]);

				// The database is put back once it was backed up, whatever failed after: a migration
				// half applied, or a later step of a release whose migrations the old one cannot read.
				$restored       = null;
				$restore_failed = null;

				if ($backed && null !== ($file = $this->backupFile())) {
					$restore = $this->restoreStep($name, $file, $host);

					$notify($restore, 'restoring', ['file' => $file]);

					$restore_failed = $this->runQuietly($host, $restore, $log);
					$restored       = null === $restore_failed ? $file : null;

					$notify($restore, 'restored', ['file' => $file, 'output' => $restore_failed ?? '']);
				}

				// Before the swap nothing is serving the new release, so the code needs no change.
				// After it, the release is live and broken: put the old one back.
				$rolled_back     = null;
				$rollback_failed = null;

				if ($live && null !== $previous) {
					$notify($step, 'rolling-back', ['to' => $previous]);

					// Stopped at the first step that fails: what follows it assumes it ran, and a
					// rollback half done is said as such, never as done.
					foreach ($this->rollbackSteps($previous, $host) as $back) {
						$failed = $this->runQuietly($host, $back, $log);

						if (null !== $failed) {
							$rollback_failed = ['step' => $back->name, 'output' => \substr($failed, -2000)];

							break;
						}
					}

					if (null === $rollback_failed) {
						$rolled_back = $previous;

						$notify($step, 'rolled-back', ['to' => $previous]);
					} else {
						$notify($step, 'rollback-failed', ['to' => $previous, ...$rollback_failed]);
					}
				}

				$this->finish($host, $name, $started, $timings, $log, [
					'failed_step'     => $step->name,
					'rolled_back_at'  => null === $rolled_back ? null : \time(),
					'rolled_back_to'  => $rolled_back,
					'rollback_failed' => $rollback_failed,
				]);

				throw new RuntimeException(\sprintf(
					'Deploy step "%s" failed on: %s%s%s%s%s',
					$step->name,
					$command,
					self::tailOf($output),
					null === $restore_failed ? '' : \PHP_EOL . 'THE DATABASE WAS NOT RESTORED from ' . $this->backupFile()
						. ': restore it with "oz db restore --file=' . $this->backupFile() . '". It said: '
						. \trim(\substr($restore_failed, -500)),
					$held ? \PHP_EOL . 'MAINTENANCE IS STILL ON: the database may be half migrated. Check'
						. ' the live release, then run "oz maintenance off" in it.' : '',
					null === $rollback_failed ? '' : \PHP_EOL . \sprintf(
						'THE ROLLBACK TO %s FAILED at its step "%s": check where `current` points. It said: %s',
						$previous ?? 'the previous release',
						$rollback_failed['step'],
						\trim(\substr($rollback_failed['output'], -500))
					)
				), [
					'_step'        => $step->name,
					'_command'     => $command,
					'_output'      => $tail,
					'_rolled_back' => $rolled_back ?? false,
					'_rollback_failed' => $rollback_failed,
					'_maintenance' => $held,
					'_restored'    => $restored,
					'_restore_failed' => null !== $restore_failed,
					'_duration'    => \round(\microtime(true) - $started, 3),
					'_timings'     => $timings,
				]);
			}

			$duration  = \round(\microtime(true) - $step_from, 3);
			$ran[]     = $step->name;
			$timings[] = ['name' => $step->name, 'duration' => $duration];
			$log[]     = \sprintf('  %s: ok (%.3f s)', $step->name, $duration);

			$notify($step, 'done', ['duration' => $duration]);

			if (self::STEP_GO_LIVE === $step->name) {
				$live = true;
			} elseif (self::STEP_BACKUP === $step->name) {
				$backed = true;
			} elseif (self::STEP_MAINTENANCE_ON === $step->name) {
				$held = true;
			} elseif (self::STEP_MAINTENANCE_OFF === $step->name) {
				$held = false;
			}
		}

		$duration = $this->finish($host, $name, $started, $timings, $log, []);

		return [
			'steps'    => $ran,
			'timings'  => $timings,
			'duration' => $duration,
			'log'      => ReleaseLayout::logFile($this->root, $name),
			'backup'   => $this->backupFile(),
			'warnings' => $warnings,
		];
	}

	/**
	 * Restores the database from a backup, with the `oz` of a release (`oz db restore`).
	 */
	public function restoreStep(string $release, string $file, ?HostInterface $host = null): ProvisionStep
	{
		$project = ReleaseLayout::record($this->root, $release, $host)['project'] ?? $this->project;
		$dir     = ReleaseLayout::releaseDir($this->root, $release) . ('' === $project ? '' : DS . $project);

		return new ProvisionStep(
			self::STEP_RESTORE,
			\sprintf('Restore the database from the backup taken before the migrations of %s.', $release),
			[
				\sprintf(
					'cd %s && %s %s db restore --file=%s',
					\escapeshellarg($dir),
					\escapeshellarg($this->php()),
					\escapeshellarg($dir . DS . 'vendor' . DS . 'bin' . DS . 'oz'),
					\escapeshellarg($file)
				),
			],
			timeout: self::MIGRATIONS_TIMEOUT,
		);
	}

	/**
	 * Runs a step's commands to the end of the first that fails, logging them.
	 *
	 * @param list<string> $log
	 *
	 * @return null|string null when every command succeeded, else what the failed one printed
	 */
	private function runQuietly(HostInterface $host, ProvisionStep $step, array &$log): ?string
	{
		$log[] = \sprintf('> %s: %s', $step->name, $step->reason);

		foreach ($step->commands as $command) {
			$output = '';
			$log[]  = '$ ' . $command;

			if (0 !== $host->run($command, $output)) {
				$log[] = \rtrim($output);
				$log[] = \sprintf('! %s failed', $step->name);

				return '' === $output ? 'exit status not 0' : $output;
			}

			'' === \trim($output) || $log[] = \rtrim($output);
		}

		$log[] = \sprintf('  %s: ok', $step->name);

		return null;
	}

	/**
	 * Writes the run's log, and completes the release's record with the steps' durations and the
	 * run's: the record exists once its step ran, and a run that failed before it has none to complete.
	 *
	 * @param list<array{name: string, duration: float}> $timings
	 * @param list<string>                               $log
	 * @param array<string, mixed>                       $fields
	 *
	 * @return float the run's duration, in seconds
	 */
	private function finish(
		HostInterface $host,
		string $name,
		float $started,
		array $timings,
		array $log,
		array $fields
	): float {
		$duration = \round(\microtime(true) - $started, 3);
		$log[]    = \sprintf('= %s after %.3f s', isset($fields['failed_step']) ? 'failed' : 'done', $duration);

		$host->writeFile(ReleaseLayout::logFile($this->root, $name), \implode("\n", $log) . "\n");

		ReleaseLayout::updateRecord($this->root, $name, [
			'duration' => $duration,
			'steps'    => $timings,
			...$fields,
		], $host);

		return $duration;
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
		// Where the live release has its project: its record says, where it has one.
		$project = ReleaseLayout::record($this->root, $live, $host)['project'] ?? $this->project;
		$dir     = ReleaseLayout::releaseDir($this->root, $live) . ('' === $project ? '' : DS . $project);
		$output  = '';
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
	 * Writes the release's own `.env` through the host's secret writer: the content travels as the
	 * file's content, never as an argument of a command, and is created readable by its owner alone.
	 *
	 * @throws RuntimeException when it cannot be written; the error never holds the content
	 */
	private function writeEnv(HostInterface $host, string $project): void
	{
		$file = $project . DS . '.env';

		if (!$host->writeSecret($file, (string) $this->env)) {
			throw new RuntimeException(\sprintf(
				'Deploy step "%s" failed: unable to write %s.',
				self::STEP_ENV,
				$file
			), [
				'_step'        => self::STEP_ENV,
				'_command'     => '',
				'_output'      => '',
				'_rolled_back' => false,
				'_maintenance' => false,
			]);
		}
	}

	/**
	 * Writes the release's record ({@see ReleaseLayout::record()}): its source, the ref it was asked
	 * for and the commit it holds -- read from the checkout for a repository, the ref itself for an
	 * archive when that ref is a full commit hash, as a caller that made the archive passes it.
	 */
	private function recordStep(string $release, string $name): ProvisionStep
	{
		$source = $this->source();
		$ref    = '' === $this->ref ? null : $this->ref;
		$file   = \escapeshellarg(ReleaseLayout::recordFile($this->root, $name));
		$record = [
			'release' => $name,
			'source'  => $source,
			'ref'     => $ref,
			'commit'  => null,
			'project' => $this->project,
			'made_at' => \time(),
			'note'    => '' === $this->note ? null : $this->note,
			'backup'  => $this->backupFile(),
			'log'     => ReleaseLayout::logFile($this->root, $name),
		];

		if (self::SOURCE_REPOSITORY !== $source) {
			$record['commit'] = null !== $ref && 1 === \preg_match(self::COMMIT_PATTERN, $ref) ? $ref : null;

			$command = \sprintf(
				'printf %%s %s > %s',
				\escapeshellarg(\json_encode($record, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)),
				$file
			);
		} else {
			$record['commit'] = '@COMMIT@';

			// A printf format: its own `%` doubled and its own backslashes too (a JSON string escapes a
			// quote or a line break with one, which printf would read), then the commit's place made the
			// one conversion.
			$format  = \str_replace(
				'"@COMMIT@"',
				'"%s"',
				\str_replace(
					['\\', '%'],
					['\\\\', '%%'],
					\json_encode($record, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)
				)
			);
			$command = \sprintf(
				'printf %s "$(git --git-dir=%s rev-parse HEAD)" > %s',
				\escapeshellarg($format),
				\escapeshellarg($release . DS . '.git'),
				$file
			);
		}

		return new ProvisionStep(
			self::STEP_RECORD,
			'Write where the release came from, and when.',
			[$command],
		);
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
	 * Refuses a release name used before, on the host and before the checkout: a directory of that
	 * name would be checked out over, the live release's included, and a build directory left by a
	 * release of that name would be read by the new one -- what another `vendor/` generated.
	 *
	 * Run by the host's PHP and not by an `oz`: the release has none yet, and the live one may be of
	 * an OZone that does not know the check. The build directory is named as
	 * {@see InstanceLayout::releaseKey()} names it, from the real path the release's project
	 * directory will have.
	 */
	private function freshNameCommand(string $name): string
	{
		$code = <<<'PHP'
			[, $releases, $name, $project, $build, $hash] = $argv;
			$dir = $releases . '/' . $name;
			if (\file_exists($dir) || \is_link($dir)) {
				\fwrite(\STDERR, \sprintf(
					"The release \"%s\" already exists: %s. Give the release another name.\n",
					$name,
					$dir
				));
				exit(1);
			}
			$real = \realpath($releases);
			$path = (false === $real ? $releases : $real) . '/' . $name;
			$path .= '' === $project ? '' : '/' . $project;
			$key  = $build . '/' . \hash($hash, $path);
			if (\file_exists($key)) {
				\fwrite(\STDERR, \sprintf(
					"The release \"%s\" was deployed here before: its build output is still at %s."
						. " Give the release another name, or remove that directory.\n",
					$name,
					$key
				));
				exit(1);
			}
			PHP;

		return \sprintf(
			'%s -r %s -- %s %s %s %s %s',
			\escapeshellarg($this->php()),
			\escapeshellarg($code),
			\escapeshellarg(ReleaseLayout::releasesDir($this->root)),
			\escapeshellarg($name),
			\escapeshellarg($this->project),
			\escapeshellarg(InstanceLayout::buildPath($this->root)),
			\escapeshellarg(InstanceLayout::RELEASE_KEY_HASH)
		);
	}

	/**
	 * Deletes the releases beyond the last `$keep`, and never the live one, each with its build
	 * directory in the shared `.ozone/build/`.
	 */
	private function pruneCommand(): string
	{
		$dir = ReleaseLayout::releasesDir($this->root);

		// The build directory is named after the real path of the release's project directory
		// ({@see InstanceLayout::releaseKey()}), so it is computed while the release is still there,
		// by the host's PHP, and removed once the release is: a release that could not be removed
		// keeps what it compiled. Nothing is printed for a path that does not resolve.
		$key = '$p = \realpath($argv[1]); if (false !== $p) { echo \hash($argv[2], $p); }';

		// `ls -1` in version order (`v10` after `v9`, as `ReleaseLayout::releases()` sorts), all
		// but the newest $keep, and never what `current` resolves to. A loop's status is its last
		// command's, so a removal that fails before the last one is remembered and the group exits
		// with it. The PHP reads nothing of the loop's input.
		return \sprintf(
			'cd %s && ls -1 | sort -V | head -n -%d | { failed=0; while read -r old; do '
				. '[ "$(readlink -f %s)" = "$(readlink -f "$old")" ] && continue; '
				. 'key=$(%s -r %s -- "$old"%s %s </dev/null); '
				. 'if rm -rf -- "$old"; then [ -z "$key" ] || rm -rf -- %s/"$key" || failed=1; else failed=1; fi; '
				. 'done; exit $failed; }',
			\escapeshellarg($dir),
			\max(1, $this->keep),
			\escapeshellarg(ReleaseLayout::currentLink($this->root)),
			\escapeshellarg($this->php()),
			\escapeshellarg($key),
			'' === $this->project ? '' : \escapeshellarg('/' . $this->project),
			\escapeshellarg(InstanceLayout::RELEASE_KEY_HASH),
			\escapeshellarg(InstanceLayout::buildPath($this->root))
		);
	}

	/**
	 * Deletes the backups whose release is gone: a rollback restores only the backup of a release it
	 * leaves, and it can only leave a release that is still there.
	 */
	private function pruneBackupsCommand(): string
	{
		return \sprintf(
			'cd %s 2>/dev/null || exit 0; for f in *.dump; do [ -e "$f" ] || continue; '
				. '[ -d %s/"${f%%.dump}" ] || rm -f -- "$f" "$f%s"; done; true',
			\escapeshellarg(\rtrim($this->root, DS) . DS . ReleaseLayout::BACKUPS),
			\escapeshellarg(ReleaseLayout::releasesDir($this->root)),
			NativeDump::MARKER_SUFFIX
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
