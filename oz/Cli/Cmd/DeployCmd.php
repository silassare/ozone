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

namespace OZONE\Core\Cli\Cmd;

use Kli\KliAction;
use Kli\KliArgs;
use Kli\Types\KliTypeNumber;
use Override;
use OZONE\Core\App\InstanceLayout;
use OZONE\Core\Cli\Cli;
use OZONE\Core\Cli\Command;
use OZONE\Core\Cli\Deploy\DeployInitializer;
use OZONE\Core\Cli\Deploy\DeployInstaller;
use OZONE\Core\Cli\Deploy\DistArchive;
use OZONE\Core\Cli\Deploy\ReleaseLayout;
use OZONE\Core\Cli\Deploy\Releaser;
use OZONE\Core\Cli\Process;
use OZONE\Core\Cli\Server\Enums\PackageManager;
use OZONE\Core\Cli\Server\Interfaces\HostInterface;
use OZONE\Core\Cli\Server\ProvisionStep;
use OZONE\Core\Cli\Server\SshHost;
use OZONE\Core\Cli\Utils\Utils;
use OZONE\Core\Exceptions\RuntimeException;
use PHPUtils\Env\EnvParser;
use PHPUtils\Json;
use Throwable;

/**
 * Class DeployCmd.
 *
 * Generates a project's deployment files.
 *
 * They are generated into the project and committed: a deployment that lives in the repository can
 * be reviewed, and a server can be rebuilt from it. Nothing here touches a server -- that is
 * `oz server provision` for the host, and the generated files for the rest.
 */
final class DeployCmd extends Command
{
	/** A systemd unit's name, as `--unit` takes one. */
	public const string UNIT_PATTERN = '~^[A-Za-z0-9@._:-]+$~';

	/** What `deploy status` asks the live release, by the key it answers under. */
	public const array STATUS_PARTS = [
		'maintenance' => 'maintenance status',
		'cron'        => 'cron status',
		'jobs'        => 'jobs status',
	];

	/**
	 * Writes the deployment files.
	 */
	public function init(KliArgs $args): void
	{
		Utils::assertProjectLoaded();

		$cli   = $this->getCli();
		$force = (bool) $args->get('force');
		$env   = [];

		foreach ((array) $args->get('pool-env') as $pair) {
			$pair = (string) $pair;
			$at = \strpos($pair, '=');

			if (false === $at) {
				$cli->error(\sprintf('--pool-env takes NAME=value: "%s" has no "=".', $pair));

				return;
			}

			$env[\substr($pair, 0, $at)] = \substr($pair, $at + 1);
		}

		$initializer = new DeployInitializer(
			(string) $args->get('target'),
			(string) $args->get('ci'),
			Utils::parseList((string) $args->get('scopes')),
			(string) $args->get('user'),
			(string) $args->get('web-user'),
			(string) $args->get('branch'),
			(string) $args->get('max-body-size'),
			!$args->get('no-preload'),
			(string) $args->get('cron'),
			(string) $args->get('php'),
			web_server: (string) $args->get('web-server'),
			slug: '' === (string) $args->get('slug') ? null : (string) $args->get('slug'),
			brotli: !$args->get('no-brotli'),
			listen: '' === (string) $args->get('listen') ? null : (string) $args->get('listen'),
			open_basedir: \array_values(\array_map(\strval(...), (array) $args->get('open-basedir'))),
			pool_env: $env,
		);

		$plan = $initializer->plan();

		if ($plan->isEmpty()) {
			$cli->info('Nothing to generate.');

			return;
		}

		if ($args->get('dry-run')) {
			foreach ($plan->files() as $file) {
				$cli->writeLn(\sprintf('%s -- %s', $file->path, $file->reason));
			}

			$cli->info('Nothing was written (--dry-run).');

			return;
		}

		$result = $plan->write(app()->getProjectDir(), $force);

		foreach ($result['written'] as $path) {
			$cli->success($path);
		}

		foreach ($result['skipped'] as $path) {
			// Never silently: these files are edited after generation (a domain, a certificate path,
			// a worker count), and replacing one would throw that away.
			$cli->info(\sprintf('%s: already there, kept (use --force to replace)', $path));
		}

		$cli->writeLn();
		$cli->info(\sprintf(
			'%d file(s) written, %d kept. Review them, commit them, then install them on the server.',
			\count($result['written']),
			\count($result['skipped'])
		));

		if (DeployInitializer::TARGET_BARE === $args->get('target')) {
			$cli->writeLn('The generated files are not installed: copy them where their header says,'
				. ' then reload nginx, php-fpm and systemd.');
		}
	}

	/**
	 * Deploys a release.
	 */
	public function run(KliArgs $args): void
	{
		$cli     = $this->getCli();
		$root    = \rtrim((string) $args->get('root'), DS);
		$host    = self::hostFromArgs($args);
		$uploads = [];
		$temps   = [];
		$project = \trim((string) $args->get('project'), '/');

		// On a server, a local archive or bundle file is copied into the deploy root first: the server
		// cannot read this machine. A directory or URL is the server's own. The copy is this run's,
		// and goes once the run is over; a file of the server's own is left where it is.
		$source = static function (string $path) use ($host, $root, &$uploads): string {
			if ('' === $path || $host->isLocal() || !\is_file($path)) {
				return $path;
			}

			$remote           = $root . DS . 'uploads' . DS . \basename($path);
			$uploads[$remote] = $path;

			return $remote;
		};

		// Before the host is asked anything, its PHP among them.
		if (null !== $args->get('retry-after') && !$args->get('maintenance')) {
			$cli->error('--retry-after is the Retry-After of the maintenance: it needs --maintenance.');

			return;
		}

		$repository = (string) $args->get('repository');
		$archive    = (string) $args->get('archive');
		$dist       = (string) $args->get('dist');
		$given      = \count(\array_filter([$repository, $archive, $dist], static fn (string $v): bool => '' !== $v));

		if (1 !== $given) {
			$cli->error('Give the code to deploy, one source: --repository (with --ref), --archive or --dist.');

			return;
		}

		$env     = self::envFileFromArgs($args);
		$dry_run = (bool) $args->get('dry-run');

		try {
			// Packed for a run only: a dry run lists the steps over the name the archive would have.
			if ('' !== $dist && $dry_run) {
				$archive = \rtrim($dist, DS) . '.tar.gz';
			} elseif ('' !== $dist) {
				$archive = DistArchive::pack($dist, $project);
				$temps[] = $archive;
			}

			$ref      = (string) $args->get('ref');
			$releaser = new Releaser(
				$root,
				$source($repository),
				'' === $ref && '' !== $repository ? 'main' : $ref,
				(string) $args->get('release'),
				(int) $args->get('keep'),
				!$args->get('skip-migrations'),
				($url = (string) $args->get('health-url')) === '' ? null : $url,
				Utils::parseList((string) $args->get('restart')),
				php: Process::hostPhpBinary($host, (string) $args->get('php')),
				archive: $source($archive),
				maintenance: (bool) $args->get('maintenance'),
				retry_after: null === ($retry = $args->get('retry-after')) ? null : (int) $retry,
				prebuilt: '' !== $dist,
				project: $project,
				env: $env,
				env_group: (string) $args->get('env-group'),
				note: (string) $args->get('note'),
				before_live: (string) $args->get('before-live'),
				health_wait: (int) $args->get('health-wait'),
			);

			$this->deploy($host, $root, $releaser, $uploads, $dry_run);
		} finally {
			foreach ($temps as $temp) {
				\is_file($temp) && \unlink($temp);
			}
		}
	}

	/**
	 * Lists the steps of a release, then runs them; in JSON mode, answers what happened either way.
	 *
	 * @param array<string, string> $uploads the files to copy to the host first, local path by path on the host
	 */
	private function deploy(HostInterface $host, string $root, Releaser $releaser, array $uploads, bool $dry_run): void
	{
		$cli      = $this->getCli();
		$name     = $releaser->releaseName();
		$previous = ReleaseLayout::currentRelease($root, $host);

		$cli->writeLn(\sprintf('Host:        %s', $host->describe()));
		$cli->writeLn(\sprintf('Deploy root: %s', $root));
		$cli->writeLn(\sprintf('Release:     %s', $name));
		$cli->writeLn(\sprintf('Current:     %s', $previous ?? '(none)'));
		$cli->writeLn();

		$steps = $releaser->steps();

		foreach ($steps as $step) {
			$cli->writeLn(\sprintf('[%s] %s', $step->name, $step->reason));

			foreach ($step->commands as $command) {
				$cli->writeLn('        ' . $command);
			}
		}

		$cli->writeLn();

		$report = [
			'root'     => $root,
			'host'     => $host->describe(),
			'release'  => $name,
			'previous' => $previous,
			'source'   => $releaser->source(),
		];

		if ($dry_run) {
			$cli->info('Nothing was run (--dry-run).');

			if (Cli::inJsonMode()) {
				$cli->writeJson([
					...$report,
					'dry_run' => true,
					'steps'   => \array_map(
						static fn (ProvisionStep $step): array => [
							'name'     => $step->name,
							'reason'   => $step->reason,
							'commands' => $step->commands,
						],
						$steps
					),
				]);
			}

			return;
		}

		try {
			foreach ($uploads as $remote => $local) {
				if (!$host->upload($local, $remote)) {
					$cli->error(\sprintf(
						'Unable to copy %s to %s on %s.',
						$local,
						$remote,
						$host->describe()
					));

					return;
				}
			}

			Cli::writeJsonEvent('started', [...$report, 'steps' => \array_map(
				static fn (ProvisionStep $step): array => ['name' => $step->name, 'reason' => $step->reason],
				$steps
			)]);

			$ran = $releaser->run($host, static function (
				ProvisionStep $step,
				string $state,
				array $info = []
			) use (
				$cli
			): void {
				self::streamStep($step, $state, $info);

				match ($state) {
					'running'      => $cli->writeLn('> ' . $step->name),
					'done'         => $cli->success(\sprintf('  %s: ok (%.1f s)', $step->name, (float) ($info['duration'] ?? 0))),
					'restoring'    => $cli->writeLn('> ' . $step->name),
					'restored'     => '' === ($info['output'] ?? '')
						? $cli->success('  ' . $step->name . ': the database was restored')
						: $cli->error('  ' . $step->name . ': THE DATABASE WAS NOT RESTORED', true, null),
					'rolling-back' => $cli->error(
						'  ' . $step->name . ': failed after going live, rolling back',
						true,
						null
					),
					'failed'       => Releaser::STEP_PRUNE === $step->name
						? $cli->warn('  ' . $step->name . ': failed, the release stays live')
						: $cli->error('  ' . $step->name . ': failed', true, null),
					default        => null,
				};
			});
		} catch (RuntimeException $e) {
			if (!Cli::inJsonMode()) {
				throw $e;
			}

			$data = $e->getData(true);

			$cli->writeJson([
				...$report,
				'live'           => ReleaseLayout::currentRelease($root, $host),
				'failed_step'    => \is_string($data['_step'] ?? null) ? $data['_step'] : null,
				'rolled_back_to' => \is_string($data['_rolled_back'] ?? null) ? $data['_rolled_back'] : null,
				// `{step, output}` where the rollback that followed the failure did not complete.
				'rollback_failed' => \is_array($data['_rollback_failed'] ?? null) ? $data['_rollback_failed'] : null,
				'restored'       => \is_string($data['_restored'] ?? null) ? $data['_restored'] : null,
				'restore_failed' => true === ($data['_restore_failed'] ?? false),
				'maintenance_on' => true === ($data['_maintenance'] ?? false),
				'output'         => \is_string($data['_output'] ?? null) ? $data['_output'] : '',
				'duration'       => \is_float($data['_duration'] ?? null) ? $data['_duration'] : null,
				'timings'        => \is_array($data['_timings'] ?? null) ? $data['_timings'] : [],
				'log'            => ReleaseLayout::logFile($root, $name),
				'record'         => ReleaseLayout::record($root, $name, $host),
			], false, 1, $e->getMessage());
		} finally {
			// A copy uploaded is this run's own: it goes once the run is over, whatever the run did.
			foreach (\array_keys($uploads) as $remote) {
				$host->run(\sprintf('rm -f %s', \escapeshellarg($remote)));
			}
		}

		$cli->success(\sprintf('Release %s is live (%d steps, %.1f s).', $name, \count($ran['steps']), $ran['duration']));

		foreach ($ran['warnings'] as $warning) {
			$cli->warn(\sprintf(
				'Step "%s" failed on: %s%s%s',
				$warning['step'],
				$warning['command'],
				\PHP_EOL,
				$warning['output']
			));
		}

		if (Cli::inJsonMode()) {
			$cli->writeJson([
				...$report,
				'live'     => $name,
				'steps'    => $ran['steps'],
				'timings'  => $ran['timings'],
				'duration' => $ran['duration'],
				'backup'   => $ran['backup'],
				'log'      => $ran['log'],
				'warnings' => $ran['warnings'],
				'record'   => ReleaseLayout::record($root, $name, $host),
			]);
		}
	}

	/**
	 * Says a step's event as a line of JSON, in JSON stream mode.
	 *
	 * @param array<string, mixed> $info
	 */
	private static function streamStep(ProvisionStep $step, string $state, array $info): void
	{
		match ($state) {
			'running'      => Cli::writeJsonEvent('step_started', ['step' => $step->name, 'reason' => $step->reason]),
			'done'         => Cli::writeJsonEvent('step_done', ['step' => $step->name, 'duration' => $info['duration'] ?? null]),
			'failed'       => Releaser::STEP_PRUNE === $step->name
				? Cli::writeJsonEvent('warning', [
					'step'     => $step->name,
					'duration' => $info['duration'] ?? null,
					'output'   => $info['output'] ?? '',
				])
				: Cli::writeJsonEvent('step_failed', [
					'step'     => $step->name,
					'duration' => $info['duration'] ?? null,
					'output'   => $info['output'] ?? '',
				]),
			'restoring'    => Cli::writeJsonEvent('restoring', ['step' => $step->name, 'file' => $info['file'] ?? null]),
			'restored'     => Cli::writeJsonEvent('restored', [
				'step'   => $step->name,
				'file'   => $info['file'] ?? null,
				'ok'     => '' === ($info['output'] ?? ''),
				'output' => $info['output'] ?? '',
			]),
			'rolling-back' => Cli::writeJsonEvent('rolling_back', ['step' => $step->name, 'to' => $info['to'] ?? null]),
			'rolled-back'  => Cli::writeJsonEvent('rolled_back', ['step' => $step->name, 'to' => $info['to'] ?? null]),
			'rollback-failed' => Cli::writeJsonEvent('rollback_failed', [
				'step'     => $step->name,
				'to'       => $info['to'] ?? null,
				'at_step'  => $info['step'] ?? null,
				'output'   => $info['output'] ?? '',
			]),
			default        => null,
		};
	}

	/**
	 * The release's own `.env` given with `--env-file`: read from a file of this machine, or from the
	 * standard input with `-`, so the secrets it holds are never on a command line. Null when none
	 * is given, and the deploy root's is linked.
	 *
	 * @throws RuntimeException when it cannot be read, or is no env file
	 */
	private static function envFileFromArgs(KliArgs $args): ?string
	{
		$from = (string) $args->get('env-file');

		if ('' === $from) {
			return null;
		}

		$content = '-' === $from ? \stream_get_contents(\STDIN) : @\file_get_contents($from);

		if (false === $content) {
			throw new RuntimeException(\sprintf('Unable to read the env file %s.', '-' === $from ? '(stdin)' : $from));
		}

		// Read as the release will read it, so a file it would refuse, or one saying nothing, stops the
		// deploy here. What it says is never repeated in the error, which reaches logs and terminals.
		try {
			$values = EnvParser::fromString($content)->getEnvs();
		} catch (Throwable) {
			$values = [];
		}

		if ([] === $values) {
			throw new RuntimeException(\sprintf(
				'The env file %s is not one a release can read, or holds no variable.',
				'-' === $from ? '(stdin)' : $from
			));
		}

		return $content;
	}

	/**
	 * Points `current` back at a previous release, after restoring the database from the backup taken
	 * before the migrations of the release left ({@see Releaser::backupToRestore()}); refused where
	 * that backup is missing, unless `--code-only`, which moves the code alone.
	 */
	public function rollback(KliArgs $args): void
	{
		$cli       = $this->getCli();
		$root      = \rtrim((string) $args->get('root'), DS);
		$to        = (string) $args->get('to');
		$host      = self::hostFromArgs($args);
		$from      = ReleaseLayout::currentRelease($root, $host);
		$code_only = (bool) $args->get('code-only');

		if ('' === $to) {
			$to = (string) ReleaseLayout::previousRelease($root, $host);

			if ('' === $to) {
				$cli->error('There is no previous release to roll back to.');

				return;
			}
		}

		if (null === $from) {
			$cli->error(\sprintf('Nothing is live in %s: there is nothing to roll back.', $root));

			return;
		}

		$dry_run  = (bool) $args->get('dry-run');
		$releaser = new Releaser(
			$root,
			'',
			'main',
			'',
			5,
			false,
			null,
			Utils::parseList((string) $args->get('restart')),
			php: $code_only ? null : Process::hostPhpBinary($host, (string) $args->get('php')),
		);
		$restore  = $code_only ? null : $releaser->backupToRestore($from, $to, $host);
		$steps    = $releaser->rollbackSteps($to, $host, $restore);

		foreach ($steps as $step) {
			$cli->writeLn(\sprintf('[%s] %s', $step->name, $step->reason));

			foreach ($step->commands as $command) {
				$cli->writeLn('        ' . $command);
			}
		}

		$report = [
			'root'      => $root,
			'from'      => $from,
			'to'        => $to,
			'code_only' => $code_only,
			'restored'  => $restore,
		];

		if ($dry_run) {
			$cli->info('Nothing was run (--dry-run).');

			if (Cli::inJsonMode()) {
				$cli->writeJson([...$report, 'live' => $from, 'dry_run' => true]);
			}

			return;
		}

		foreach ($steps as $step) {
			foreach ($step->commands as $command) {
				$output = '';

				if (0 !== $host->run($command, $output)) {
					$message = Releaser::STEP_RESTORE === $step->name
						? \sprintf('The database could not be restored, and nothing was rolled back: %s', \trim(\substr($output, -1000)))
						: \sprintf('Rollback failed on: %s', $command);

					if (Cli::inJsonMode()) {
						$cli->writeJson(\array_merge($report, [
							'live'        => ReleaseLayout::currentRelease($root, $host),
							'restored'    => Releaser::STEP_RESTORE === $step->name ? null : $restore,
							'failed_step' => $step->name,
							'output'      => \substr($output, -2000),
						]), false, 1, $message);
					}

					$cli->error($message);

					return;
				}
			}
		}

		// Every release left says when it was left and for which: the history `releases` shows.
		$releases = ReleaseLayout::releases($root, $host);
		$at_to    = \array_search($to, $releases, true);
		$at_from  = \array_search($from, $releases, true);

		if (false !== $at_to && false !== $at_from && $at_from > $at_to) {
			foreach (\array_slice($releases, $at_to + 1, $at_from - $at_to) as $left) {
				ReleaseLayout::updateRecord($root, $left, ['rolled_back_at' => \time(), 'rolled_back_to' => $to], $host);
			}
		} else {
			ReleaseLayout::updateRecord($root, $from, ['rolled_back_at' => \time(), 'rolled_back_to' => $to], $host);
		}

		$cli->success(\sprintf('Rolled back to %s.', $to));

		if (null !== $restore) {
			$cli->info(\sprintf(
				'The database was restored from the backup taken before the migrations of %s: what was written since is gone.',
				$restore['release']
			));
		} elseif ($code_only) {
			$cli->info('The database was left as it is (--code-only): check that the schema still fits this release.');
		} else {
			$cli->info('No release left behind ran migrations: the database was left as it is.');
		}

		if (Cli::inJsonMode()) {
			$cli->writeJson([...$report, 'live' => $to]);
		}
	}

	/**
	 * Installs on a server what `oz deploy init --target=bare` wrote into the project's `deploy/`.
	 */
	public function install(KliArgs $args): void
	{
		Utils::assertProjectLoaded();

		$cli     = $this->getCli();
		$dry_run = (bool) $args->get('dry-run');
		$host    = self::hostFromArgs($args);
		// Into /etc: a user other than root installs through sudo, where it asks no password.
		$host    = $host instanceof SshHost ? $host->asRoot() ?? $host : $host;
		$source  = app()->getProjectDir()->resolve('deploy');

		if (!\is_dir($source)) {
			$cli->error(\sprintf('Nothing to install: %s does not exist. Run `oz deploy init --target=bare` first.', $source));

			return;
		}

		if (!$dry_run && !$host->isRoot()) {
			$cli->error(\sprintf(
				'Installing writes to /etc: run it as root on %s, or as a user who may sudo without a password.',
				$host->describe()
			));

			return;
		}

		$answer = new DeployInstaller(PackageManager::detect($host), $source)->install($host, $dry_run);
		$failed = $answer['failed'];
		$report = ['host' => $host->describe(), 'dry_run' => $dry_run, ...$answer];

		if (Cli::inJsonMode()) {
			null === $failed
				? $cli->writeJson($report)
				: $cli->writeJson($report, false, 1, \sprintf('"%s" failed: %s', $failed['command'], $failed['output']));
		}

		foreach ($answer['files'] as $file) {
			$cli->writeLn(\sprintf('%-11s %s -> %s', $file['state'], $file['source'], $file['target']));

			if ($dry_run && null !== $file['diff']) {
				$cli->writeLn($file['diff']);
			}
		}

		foreach ($answer['reloads'] as $reload) {
			$cli->writeLn(\sprintf('%s %s', $dry_run ? 'would run' : ($reload['ok'] ? 'ran' : 'FAILED'), $reload['command']));
		}

		if (null !== $failed) {
			$cli->error(\sprintf(
				'"%s" failed%s: %s',
				$failed['command'],
				\in_array($failed['kind'], [DeployInstaller::KIND_NGINX, DeployInstaller::KIND_APACHE, DeployInstaller::KIND_CADDY], true)
					? ', and its files were put back as they were'
					: '',
				$failed['output']
			));

			return;
		}

		$cli->info(0 === $answer['changed']
			? 'Nothing changed.'
			: \sprintf('%d file(s) %s.', $answer['changed'], $dry_run ? 'would change (--dry-run)' : 'installed'));
	}

	/**
	 * Lists the releases of a deploy root.
	 */
	public function releases(KliArgs $args): void
	{
		$cli  = $this->getCli();
		$root = \rtrim((string) $args->get('root'), DS);
		$host = self::hostFromArgs($args);

		if ($args->get('json')) {
			$deployed = ReleaseLayout::isDeployRoot($root, $host);

			$releases = $deployed ? ReleaseLayout::releases($root, $host) : [];
			$records  = [];

			foreach ($releases as $release) {
				$records[$release] = ReleaseLayout::record($root, $release, $host);
			}

			$cli->writeJson([
				'root'     => $root,
				'deployed' => $deployed,
				'current'  => $deployed ? ReleaseLayout::currentRelease($root, $host) : null,
				'releases' => $releases,
				'records'  => Json::map($records),
				'next'     => ReleaseLayout::nextNumbered($releases),
			]);
		}

		if (!ReleaseLayout::isDeployRoot($root, $host)) {
			$cli->info(\sprintf('No releases in %s: nothing was deployed there.', $root));

			return;
		}

		$current = ReleaseLayout::currentRelease($root, $host);

		foreach (ReleaseLayout::releases($root, $host) as $release) {
			$cli->writeLn(\sprintf('%s %s', $release === $current ? '*' : ' ', $release));
		}
	}

	/**
	 * Lists the log files of a deploy root, or shows the last lines of one of them, or of a service's
	 * journal.
	 */
	public function logs(KliArgs $args): void
	{
		$cli   = $this->getCli();
		$root  = \rtrim((string) $args->get('root'), DS);
		$host  = self::hostFromArgs($args);
		$file  = (string) $args->get('file');
		$unit  = (string) $args->get('unit');
		$lines = (int) $args->get('lines');
		$dir   = InstanceLayout::path($root, InstanceLayout::LOGS);
		$files = self::logFiles($host, $dir);
		$shown = [];

		if ('' !== $file && '' !== $unit) {
			$cli->error('Show one log at a time: --file, or --unit.');

			return;
		}

		if ('' !== $file) {
			if (!\in_array($file, \array_column($files, 'name'), true)) {
				$cli->error(\sprintf('There is no log file "%s" in %s on %s.', $file, $dir, $host->describe()));

				return;
			}

			$shown = self::tail($host, \sprintf('tail -n %d -- %s', $lines, \escapeshellarg($dir . DS . $file)));
		} elseif ('' !== $unit) {
			if (1 !== \preg_match(self::UNIT_PATTERN, $unit)) {
				$cli->error(\sprintf('"%s" is not the name of a service.', $unit));

				return;
			}

			$shown = self::tail($host, \sprintf(
				'journalctl --no-pager -o short-iso -n %d -u %s',
				$lines,
				\escapeshellarg($unit)
			));
		}

		if (Cli::inJsonMode()) {
			$cli->writeJson([
				'root'  => $root,
				'dir'   => $dir,
				'files' => $files,
				'file'  => '' === $file ? null : $file,
				'unit'  => '' === $unit ? null : $unit,
				'lines' => $shown,
			]);
		}

		if ('' === $file && '' === $unit) {
			if ([] === $files) {
				$cli->info(\sprintf('No log file in %s.', $dir));
			}

			foreach ($files as $one) {
				$cli->writeLn(\sprintf(
					'%s  %10d  %s',
					\gmdate('Y-m-d H:i:s', $one['modified_at']),
					$one['size'],
					$one['name']
				));
			}

			return;
		}

		foreach ($shown as $line) {
			$cli->writeLn($line, false);
		}
	}

	/**
	 * Says what a deploy root serves: its live release and where it came from, and, asked of that
	 * release on its server, its maintenance, its cron and its queues.
	 */
	public function status(KliArgs $args): void
	{
		$cli      = $this->getCli();
		$root     = \rtrim((string) $args->get('root'), DS);
		$host     = self::hostFromArgs($args);
		$deployed = ReleaseLayout::isDeployRoot($root, $host);
		$current  = $deployed ? ReleaseLayout::currentRelease($root, $host) : null;
		$record   = null === $current ? null : ReleaseLayout::record($root, $current, $host);
		$report   = [
			'root'        => $root,
			'deployed'    => $deployed,
			'current'     => $current,
			'record'      => $record,
			'maintenance' => null,
			'cron'        => null,
			'jobs'        => null,
		];

		if (null !== $current) {
			$project = $record['project'] ?? '';
			$dir     = ReleaseLayout::currentLink($root) . ('' === $project ? '' : DS . $project);
			$php     = Process::hostPhpBinary($host, (string) $args->get('php'));

			foreach (self::STATUS_PARTS as $key => $ask) {
				$report[$key] = self::askRelease($host, $dir, $php, $ask);
			}
		}

		if (Cli::inJsonMode()) {
			$cli->writeJson($report);
		}

		if (!$deployed || null === $current) {
			$cli->info(\sprintf('Nothing is live in %s.', $root));

			return;
		}

		$cli->writeLn(\sprintf('Live release: %s', $current));

		if (null !== $record) {
			$cli->writeLn(\sprintf(
				'  from %s%s%s, made %s UTC',
				$record['source'],
				null === $record['ref'] ? '' : ' ' . $record['ref'],
				null === $record['commit'] || $record['commit'] === $record['ref']
					? ''
					: ' (' . $record['commit'] . ')',
				\gmdate('Y-m-d H:i:s', $record['made_at'])
			));
		}

		foreach (\array_keys(self::STATUS_PARTS) as $key) {
			$cli->writeLn(\sprintf(
				'%s: %s',
				\ucfirst($key),
				\json_encode($report[$key], \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)
			));
		}
	}

	/**
	 * The log files of a deploy root, by name, with their size and when they last changed.
	 *
	 * @return list<array{name: string, size: int, modified_at: int}>
	 */
	private static function logFiles(HostInterface $host, string $dir): array
	{
		$output = '';
		$files  = [];

		// `stat -c` is GNU's and BusyBox's alike; a missing directory is no file, not a failure.
		$host->run(\sprintf(
			'cd %s 2>/dev/null && for f in *; do [ -f "$f" ] && stat -c %s -- "$f"; done; true',
			\escapeshellarg($dir),
			\escapeshellarg('%s %Y %n')
		), $output);

		foreach (\explode("\n", $output) as $line) {
			$parts = \explode(' ', \rtrim($line, "\r"), 3);

			if (3 === \count($parts) && \ctype_digit($parts[0]) && \ctype_digit($parts[1])) {
				$files[] = ['name' => $parts[2], 'size' => (int) $parts[0], 'modified_at' => (int) $parts[1]];
			}
		}

		\usort($files, static fn (array $a, array $b): int => \strcmp($a['name'], $b['name']));

		return $files;
	}

	/**
	 * The lines a command printed, which must succeed.
	 *
	 * @return list<string>
	 *
	 * @throws RuntimeException naming the command when it fails
	 */
	private static function tail(HostInterface $host, string $command): array
	{
		$output = '';

		if (0 !== $host->run($command, $output)) {
			throw new RuntimeException(\sprintf('"%s" failed: %s', $command, \trim(\substr($output, -1000))));
		}

		$output = \rtrim(\str_replace("\r\n", "\n", $output), "\n");

		return '' === $output ? [] : \explode("\n", $output);
	}

	/**
	 * What the live release answers to an `oz` command in JSON mode: the `data` of its answer, or
	 * `{"error": ...}` when it fails, so one part that cannot be read leaves the others readable.
	 *
	 * @return array<string, mixed>
	 */
	public static function askRelease(HostInterface $host, string $dir, string $php, string $ask): array
	{
		$output  = '';
		$command = \sprintf(
			'cd %s && %s %s %s --json 2>/dev/null',
			\escapeshellarg($dir),
			\escapeshellarg($php),
			\escapeshellarg($dir . DS . 'vendor' . DS . 'bin' . DS . 'oz'),
			$ask
		);
		$code    = $host->run($command, $output);
		$start   = \strpos($output, '{');
		$answer  = false === $start ? null : \json_decode(\substr($output, $start), true);

		if (!\is_array($answer)) {
			return ['error' => \sprintf('"oz %s" answered no JSON (exit %d).', $ask, $code)];
		}

		if (0 !== ($answer['error'] ?? 1) || 0 !== $code) {
			return ['error' => \is_string($answer['msg'] ?? null) ? $answer['msg'] : \sprintf('exit %d', $code)];
		}

		$data = $answer['data'] ?? [];

		return \is_array($data) ? $data : [];
	}

	#[Override]
	protected function describe(): void
	{
		$this->description('Generate the deployment files of your project, and deploy releases.');

		$init = $this->action('init', 'Write the deployment files into the project.');

		$init->option('target', 't', [], 1)
			->description('docker: images and a compose file. bare: nginx, PHP-FPM, systemd, logrotate.')
			->string()
			->def(DeployInitializer::TARGET_DOCKER);
		$init->option('ci', 'c', [], 2)
			->description('The CI workflow to write: github (the default), or none.')
			->string()
			->def(DeployInitializer::CI_GITHUB);
		$init->option('scopes', 's', [], 3)
			->description('Comma-separated scopes to generate for; every scope of the project by default.')
			->string()
			->def('');
		$init->option('user', 'u', [], 4)
			->description('The system user PHP runs as.')
			->string()
			->def('www-data');
		$init->option('web-user', '', [], 5)
			->description('The system user the web server runs as.')
			->string()
			->def('www-data');
		$init->option('branch', 'b', [], 6)
			->description('The branch CI deploys from.')
			->string()
			->def('main');
		$init->option('max-body-size', '', [], 7)
			->description('The largest request body to accept (nginx and PHP-FPM).')
			->string()
			->def('64M');
		$init->option('dry-run', '', [], 8)
			->description('List what would be written, and write nothing.')
			->bool()
			->def(false);
		$init->option('force', 'f', [], 9)
			->description('Replace files that are already there.')
			->bool()
			->def(false);
		$init->option('no-preload', '', [], 10)
			->description('For --target=bare: leave OPcache preloading out of the PHP-FPM setup.')
			->bool()
			->def(false);
		$init->option('cron', '', [], 11)
			->description(
				'For --target=bare: "timer" (a systemd timer runs `oz cron run` every minute) or "daemon"'
					. ' (`oz cron work`, a long-running process, as a service).'
			)
			->string()
			->def(DeployInitializer::CRON_TIMER);
		$init->option('php', '', [], 12)
			->description(
				'For --target=bare: the absolute path of the PHP command line the systemd units run `oz`'
					. ' with; this machine\'s by default (OZ_PHP_CLI_BINARY, or the one running `oz`).'
			)
			->string()
			->def('');
		$init->option('web-server', '', [], 13)
			->description(
				'For --target=bare: the web server to write the sites for, nginx, apache or caddy. A scope'
					. ' taking custom domains also gets the site answering them, and a root timer for'
					. ' `oz domains certify`.'
			)
			->string()
			->def('nginx');
		$init->option('no-brotli')
			->description(
				'For --target=bare with nginx: compress with gzip alone, for a server whose nginx has no'
					. ' brotli module (`oz server provision` installs it where the distribution has it).'
			)
			->bool()
			->def(false);
		$init->option('listen')
			->description(
				'For --target=bare: what the sites listen on in place of port 80, a port or an address'
					. ' and a port (127.0.0.1:5300, [::1]:5300), for a site behind a proxy.'
			)
			->string()
			->def('');
		$init->option('open-basedir')
			->description(
				'For --target=bare: a directory the PHP-FPM pools may read besides the project\'s, an'
					. ' absolute path added to open_basedir; once per directory.'
			)
			->repeatable()
			->string();
		$init->option('pool-env')
			->description(
				'For --target=bare: a variable added to each PHP-FPM pool\'s environment, NAME=value;'
					. ' once per variable.'
			)
			->repeatable()
			->string();
		$init->option('slug')
			->description(
				'For --target=bare: the name the units, pools, sites and files are named after, a slug;'
					. ' made from OZ_PROJECT_NAME by default, so renaming the project renames them.'
			)
			->string()
			->def('');

		$init->handler($this->init(...));

		$install = $this->action('install', 'Install on a server the files `oz deploy init --target=bare` wrote.');

		$install->option('dry-run')
			->description('Show what would change, as diffs, and what would be reloaded; change nothing.')
			->bool()
			->def(false);
		self::withJsonSupport($install);
		self::withHostOptions($install);
		$install->handler($this->install(...));

		// action: deploy run
		$run = $this->action('run', 'Deploy a release, atomically.');
		self::rootOption($run, 1);
		$run->option('repository', 'r', [], 2)
			->description('The git repository to deploy from: a URL, a path or a bundle file (git bundle create).')
			->string()
			->def('');
		$run->option('ref', '', [], 3)
			->description(
				'The branch, tag or full commit hash to deploy from the repository; main by default. With'
					. ' --archive or --dist, the ref they were made from, kept in the release\'s record.'
			)
			->string()
			->def('');
		$run->option('archive', 'a')
			->description('A tar.gz archive of the project, as git archive writes it, instead of a repository.')
			->string()
			->def('');
		$run->option('release', '', [], 4)
			->description('The release directory name; a UTC timestamp by default.')
			->string()
			->def('');
		$run->option('keep', 'k', [], 5)
			->description('How many old releases to keep.')
			->number()
			->def(5);
		$run->option('skip-migrations', '', [], 6)
			->description('Do not run the pending migrations.')
			->bool()
			->def(false);
		$run->option('health-url', '', [], 7)
			->description('A URL that must answer after the swap; the release is rolled back otherwise.')
			->string()
			->def('');
		$run->option('health-wait')
			->description(\sprintf(
				'Seconds --health-url is asked again before the release is rolled back (%d by default).',
				Releaser::HEALTH_WAIT
			))
			->number()
			->def(Releaser::HEALTH_WAIT);
		$run->option('restart', '', [], 8)
			->description('Comma-separated systemd units to restart after the swap (workers, php-fpm).')
			->string()
			->def('');
		$run->option('dry-run', '', [], 9)
			->description('Print the steps and run nothing.')
			->bool()
			->def(false);
		$run->option('maintenance')
			->description('Hold the project under maintenance, jobs paused, from the migrations to the restart.')
			->bool()
			->def(false);
		$run->option('retry-after')
			->description('With --maintenance: the seconds a held client is told to wait (Retry-After).')
			->number(1)
			->integer();
		$run->option('php')
			->description(
				'The absolute path of the PHP command line on the host; by default the first of php8.x,'
					. ' php8x and php on its PATH (on this machine: OZ_PHP_CLI_BINARY, or the one running `oz`).'
			)
			->string()
			->def('');
		$run->option('dist')
			->description(
				'A directory of this machine holding the project built, its dependencies installed, instead of'
					. ' a repository: packed without .git and the project\'s .env, data/ and .ozone/, and'
					. ' released as it is.'
			)
			->string()
			->def('');
		$run->option('project')
			->description('Where the OZone project is in the code deployed, relative to it; at its root by default.')
			->string()
			->def('');
		$run->option('env-file')
			->description(
				'The release\'s own .env, read from this file, or from the standard input with "-": written'
					. ' into the release instead of linking the deploy root\'s, and never shown.'
			)
			->string()
			->def('');
		$run->option('env-group')
			->description('With --env-file: the group that may read it (0640); its owner alone (0600) by default.')
			->string()
			->def('');
		$run->option('before-live')
			->description(
				'A shell command run in the new release\'s project directory after its checks and before it'
					. ' serves; {php} and {oz} stand for its PHP and its oz. Its failure stops the release.'
			)
			->string()
			->def('');
		$run->option('note')
			->description('What the release is, in your words: kept in its record (`oz deploy releases`).')
			->string()
			->def('');
		self::withJsonStreamSupport($run);
		self::withHostOptions($run);
		$run->handler($this->run(...));

		// action: deploy rollback
		$rollback = $this->action('rollback', 'Point `current` back at a previous release.');
		self::rootOption($rollback, 1);
		$rollback->option('to', 't', [], 2)
			->description('The release to go back to; the one before the current by default.')
			->string()
			->def('');
		$rollback->option('restart', '', [], 3)
			->description('Comma-separated systemd units to restart.')
			->string()
			->def('');
		$rollback->option('dry-run', '', [], 4)
			->description('Print the steps and run nothing.')
			->bool()
			->def(false);
		$rollback->option('code-only')
			->description('Move the code alone and leave the database as it is, where no backup can put it back.')
			->bool()
			->def(false);
		$rollback->option('php')
			->description('The absolute path of the PHP command line on the host, which restores the database.')
			->string()
			->def('');
		self::withJsonSupport($rollback);
		self::withHostOptions($rollback);
		$rollback->handler($this->rollback(...));

		// action: deploy releases
		$releases = $this->action('releases', 'List the releases of a deploy root.');
		self::rootOption($releases, 1);

		self::withJsonSupport($releases);

		self::withHostOptions($releases);
		$releases->handler($this->releases(...));

		// action: deploy logs
		$logs = $this->action('logs', 'List the log files of a deploy root, or show the end of one.');
		self::rootOption($logs, 1);
		$logs->option('file', 'f')
			->description('The log file to show, by its name in .ozone/logs.')
			->string()
			->def('');
		$logs->option('unit', 'u')
			->description('A systemd unit whose journal to show instead (a worker, php-fpm).')
			->string()
			->def('');
		$logs->option('lines', 'n')
			->description('How many of the last lines to show.')
			->type(new KliTypeNumber()->integer()->min(1)->max(10000)->def(200));
		self::withJsonSupport($logs);
		self::withHostOptions($logs);
		$logs->handler($this->logs(...));

		// action: deploy status
		$status = $this->action(
			'status',
			'Say what a deploy root serves: its live release, its maintenance, its cron and its queues.'
		);
		self::rootOption($status, 1);
		$status->option('php')
			->description('The absolute path of the PHP command line on the host, as for deploy run.')
			->string()
			->def('');
		self::withJsonSupport($status);
		self::withHostOptions($status);
		$status->handler($this->status(...));
	}

	/**
	 * The deploy root option, shared by the release actions.
	 */
	private static function rootOption(KliAction $action, int $offset): void
	{
		$action->option('root', '', [], $offset)
			->description('The deploy root: it holds releases/, current, data/ and .ozone/.')
			->string()
			->def(\dirname(OZ_PROJECT_DIR, 2));
	}
}
