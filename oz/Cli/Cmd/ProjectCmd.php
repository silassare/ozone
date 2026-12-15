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

use JsonException;
use Kli\Exceptions\KliException;
use Kli\Exceptions\KliInputException;
use Kli\KliAction;
use Kli\KliArgs;
use OLIUP\CG\PHPClass;
use OLIUP\CG\PHPNamespace;
use Override;
use OZONE\Core\App\Context;
use OZONE\Core\App\Keys;
use OZONE\Core\App\Settings;
use OZONE\Core\Cli\Build\ProjectBuilder;
use OZONE\Core\Cli\Cli;
use OZONE\Core\Cli\Command;
use OZONE\Core\Cli\Copy\ProjectState;
use OZONE\Core\Cli\Deploy\ReleaseLayout;
use OZONE\Core\Cli\Process;
use OZONE\Core\Cli\Server\Interfaces\HostInterface;
use OZONE\Core\Cli\Server\LocalHost;
use OZONE\Core\Cli\Utils\Requirements;
use OZONE\Core\Cli\Utils\Utils;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\FS\FilesManager;
use OZONE\Core\FS\FS;
use OZONE\Core\FS\Templates;
use OZONE\Core\OZone;
use OZONE\Core\Plugins\PluginPackage;
use OZONE\Core\Scopes\Interfaces\ScopeInterface;
use OZONE\Core\Scopes\ScopeKind;
use OZONE\Core\Scopes\StateLayout;
use OZONE\Core\Utils\Random;
use PHPUtils\Str;
use SensitiveParameter;
use Throwable;

/**
 * Class ProjectCmd.
 */
final class ProjectCmd extends Command
{
	/**
	 * The environment variable naming the routing table `oz project serve` hands the built-in
	 * server's router (`oz/server.php`, which runs before any autoloader and spells it itself).
	 */
	public const string SERVER_ROUTES_ENV = 'OZ_SERVER_ROUTES';

	/**
	 * A project's prefix: two characters, a letter then a letter or a digit, for a tool that asks
	 * for one before running `project create`.
	 */
	public const string PREFIX_PATTERN = '#^[a-zA-Z][a-zA-Z0-9]$#';

	private const string NAMESPACE_PLACEHOLDER = '_Default_';

	#[Override]
	protected function describe(): void
	{
		$this->description('Manage your ozone project.');

		// action: project create
		$create = $this->action('create', 'Create new project.');
		$create->option('root-dir', 'r', [], 1)
			->prompt(true, 'The project root folder path')
			->description('The project root folder path.')
			->path()
			->dir()
			->writable()
			->def('.');
		$create->option('name', 'n', [], 2)
			->description('Your new project name.')
			->prompt(true, 'Project name')
			->required()
			->string(1, 60);
		$create->option('namespace')
			->description('The project namespace.')
			->prompt(true, 'Project namespace')
			->required()
			->string()
			->pattern(PHPNamespace::NAMESPACE_PATTERN)
			->def(self::NAMESPACE_PLACEHOLDER);
		$create->option('class-name', 'c', [], 3)
			->description('App class name.')
			->prompt(true, 'Project app class name')
			->required()
			->string(2, 30)
			->pattern(PHPClass::CLASS_NAME_PATTERN)
			->def('SampleApp');
		$create->option('prefix', 'p', [], 4)
			->description('Your new project prefix.')
			->prompt(true, 'Your new project prefix')
			->required()
			->string(2, 2)
			->pattern(self::PREFIX_PATTERN)
			->def('SA');
		$create->option('require')
			->description(
				'Comma-separated Composer packages shipping OZone plugins: installed, their plugins enabled, '
				. 'their after-create steps run, each given what follows --.'
			)
			->string();

		self::withJsonSupport($create);

		$create->handler($this->create(...));

		// action: project link
		$link = $this->action(
			'link',
			'Create the state directories and the public files symlinks, and record each scope\'s kind.'
		);
		$link->handler($this->link(...));

		// action: project backup
		$backup = $this->action('backup', 'Backup your project.');
		$backup->option('dir', 'd', [], 1)
			->description('The backup directory path.')
			->prompt(true, 'The backup directory path')
			->path()
			->dir()
			->writable()
			->def('..');
		$backup->option('full', 'f', [], 2)
			->description('Enable or disable full backup.')
			->prompt(true, 'Full backup? yes/no')
			->bool()
			->def(true);
		$backup->handler($this->backup(...));

		// action: project serve
		$serve = $this->action('serve', 'Serve your project using php built in server.');
		$serve->option('host', 'h')
			->description('The host to use.')
			->prompt(true, 'The host to use')
			->string(1, 255)
			->def('localhost');
		$serve->option('port', 'p')
			->description('The port to use.')
			->prompt(true, 'The port to use')
			->number(0, 65535);
		$serve->option('doc-root', 'r')
			->description('The document root to use.')
			->path()
			->dir();
		$serve->option('scope', 's')
			->description('The scope to use.')
			->prompt(true, 'The scope to use')
			->string(1, 255)
			->def('api');
		$serve->option('all', 'a')
			->description('Serve every scope in one server, each at its origin\'s host and its path.')
			->bool()
			->def(false);
		$serve->handler($this->serve(...));

		// action: project build
		$build = $this->action('build', 'Prepare the project for production: compile what its requests would.');
		$build->option('mode', 'm')
			->description('How the project is served: "classic" (a bootstrap per request, as PHP-FPM) or "worker".')
			->string()
			->pattern('~^(classic|worker)$~', 'The mode is "classic" or "worker".')
			->def('classic');
		$build->option('no-preload', 'n')
			->description('Do not write the preload script, which classic mode writes by default.')
			->bool()
			->def(false);
		$build->option('skip-orm', 's')
			->description('Do not generate the ORM classes: this release already did.')
			->bool()
			->def(false);
		$build->option('clear', 'c')
			->description('First remove what earlier builds and requests compiled.')
			->bool()
			->def(false);
		$build->handler($this->build(...));

		// action: project export
		$export = $this->action(
			'export',
			'Copy the project\'s state into one archive: each part chosen, from here or from a deploy root.'
		);
		self::partOptions($export, 'Copy');
		$export->option('out', 'o')
			->description('The archive to write, ending in .tar.gz; a new name in the current directory by default.')
			->string()
			->def('');
		$export->option('format')
			->description('The database\'s form: "native" (the engine\'s own dump, read by the same engine), "portable"'
				. ' (rows table by table, read by any engine and needed for an anonymised import) or "auto" (both).')
			->string()
			->pattern('~^(native|portable|auto)$~', 'The form is "native", "portable" or "auto".')
			->def(ProjectState::FORMAT_NATIVE);
		$export->option('only-manifest')
			->description('Write the manifest alone, which secrets read from a server are then added to.')
			->bool()
			->def(false);
		self::remoteOptions($export);
		self::withJsonSupport($export);
		$export->handler($this->export(...));

		// action: project import
		$import = $this->action(
			'import',
			'Write a copy made by "project export" into the project, or into a deploy root\'s live release.'
		);
		$import->option('file', 'f')
			->description('The archive to import.')
			->required()
			->string(1);
		self::partOptions($import, 'Take');
		$import->option('anonymise')
			->description('Replace the columns the schema marks personal: "auto" does it for a copy into this machine'
				. ' and not for one into a deploy root (--root), "yes" and "no" always and never.')
			->string()
			->pattern('~^(auto|yes|no)$~', 'Anonymise is "auto", "yes" or "no".')
			->def('auto');
		$import->option('replace')
			->description('Write the copy over a database that holds rows, which is refused otherwise.')
			->bool()
			->def(false);
		$import->option('take-connections')
			->description('With --secrets, write the source\'s database and object storage settings too'
				. ' (OZ_DB_*, OZ_MINIO_*), which the target keeps otherwise.')
			->bool()
			->def(false);
		self::remoteOptions($import);
		self::withJsonSupport($import);
		$import->handler($this->import(...));
	}

	/**
	 * Writes a copy of the project's state, of this project or of a deploy root's live release.
	 */
	private function export(KliArgs $args): void
	{
		$cli    = $this->getCli();
		$parts  = self::partsFromArgs($args);
		$format = (string) $args->get('format');
		$root   = \rtrim((string) $args->get('root'), DS);
		$out    = (string) $args->get('out');

		if (empty($parts) && !$args->get('only-manifest')) {
			throw new KliInputException(
				'Choose what the copy carries: --db, --files, --secrets, --jobs, --sessions, --caches.'
			);
		}

		if ('' === $out) {
			$name = '' === $root
				? (string) Settings::get('oz.config', 'OZ_PROJECT_NAME')
				: \basename($root);
			$slug = \strtolower(Str::stringToURLSlug($name));
			$out  = \getcwd() . DS . $slug . '-state-' . \gmdate('Ymd-His') . '.tar.gz';
		}

		$key = \in_array('secrets', $parts, true) ? self::keyFromStdin() : null;

		if ('' === $root) {
			Utils::assertProjectLoaded();

			$manifest = ProjectState::export($out, $parts, $format, $key);
		} else {
			$manifest = self::exportRemote($args, $root, $parts, $format, $out, $key);
		}

		$report = ['archive' => $out, 'manifest' => $manifest];

		if (Cli::inJsonMode()) {
			$cli->writeJson($report);
		}

		$cli->success(\sprintf('The copy is written: %s', $out));
		$carried = (array) $manifest['parts'];

		$cli->writeLn(\sprintf('It carries: %s', empty($carried) ? 'nothing' : \implode(', ', $carried)));
	}

	/**
	 * Writes a copy into the project, or into a deploy root's live release.
	 */
	private function import(KliArgs $args): void
	{
		$cli       = $this->getCli();
		$file      = (string) $args->get('file');
		$root      = \rtrim((string) $args->get('root'), DS);
		$replace   = (bool) $args->get('replace');
		$take      = (bool) $args->get('take-connections');
		$anonymise = match ((string) $args->get('anonymise')) {
			'yes'   => true,
			'no'    => false,
			default => '' === $root,
		};

		if (!\is_file($file)) {
			throw new KliInputException(\sprintf('%s is not a file.', $file));
		}

		$carried = (array) ProjectState::readManifest($file)['parts'];
		$parts   = self::partsFromArgs($args);

		// What the copy carries, unless the parts are named: the secrets, the jobs and the sessions
		// only when asked (see the options' help for why).
		if (empty($parts)) {
			$parts = \array_values(\array_diff(
				\array_intersect(ProjectState::PARTS, $carried),
				ProjectState::PARTS_ASKED_ONLY
			));
		}

		if (empty($parts)) {
			throw new KliInputException(\sprintf(
				'Nothing to take: the copy carries %s, and the secrets, the jobs and the sessions are taken'
					. ' only when named.',
				empty($carried) ? 'nothing' : \implode(', ', $carried)
			));
		}

		$key = \in_array('secrets', $parts, true) ? self::keyFromStdin() : null;

		if ('' === $root) {
			Utils::assertProjectLoaded();

			$done = ProjectState::import($file, $parts, $anonymise, $replace, $key, $take);
		} else {
			$done = self::importRemote($args, $root, $file, $parts, $anonymise, $replace, $take, $key);
		}

		if (Cli::inJsonMode()) {
			$cli->writeJson($done);
		}

		$cli->success(\sprintf('The copy is written: %s.', \implode(', ', $parts)));

		if (null !== ($done['db'] ?? null)) {
			$cli->writeLn(\sprintf(
				'The database was written %s%s.',
				ProjectState::FORMAT_NATIVE === $done['db'] ? 'from the native dump' : 'row by row',
				$anonymise ? ', the personal columns replaced' : ''
			));
		}

		foreach ((array) ($done['rows'] ?? []) as $table => $count) {
			$cli->writeLn(\sprintf('  %s: %d row(s)', $table, $count));
		}

		if (!empty($done['files'])) {
			$cli->writeLn(\sprintf('%d file(s) written.', $done['files']));
		}

		if (!empty($done['secrets'])) {
			$cli->writeLn($take
				? 'The secrets were written into the .env, its database and object storage settings included.'
				: 'The secrets were written into the .env, its database and object storage settings kept.');
		}
	}

	/**
	 * Runs `project export` on a deploy root's live release, brings the archive here, and adds the
	 * root's `.env` to it, sealed here: the key never reaches the server.
	 *
	 * @param list<string> $parts
	 *
	 * @return array<string, mixed> the manifest
	 */
	private static function exportRemote(
		KliArgs $args,
		string $root,
		array $parts,
		string $format,
		string $out,
		#[SensitiveParameter]
		?string $key
	): array {
		if (\file_exists($out)) {
			throw new KliInputException(\sprintf('%s exists already: give another --out.', $out));
		}

		[$host, $dir, $php] = self::liveRelease($args, $root);
		$on_host            = \array_values(\array_diff($parts, ['secrets']));
		$tmp                = self::hostTempDir($host);
		$remote             = $tmp . '/state.tar.gz';

		try {
			$flags = \implode(' ', \array_map(static fn (string $p): string => '--' . $p, $on_host));
			$data  = DeployCmd::askRelease($host, $dir, $php, \sprintf(
				'project export --out=%s --format=%s %s',
				\escapeshellarg($remote),
				\escapeshellarg($format),
				'' === $flags ? '--only-manifest' : $flags
			));

			if (isset($data['error'])) {
				throw new RuntimeException(\sprintf(
					'The export on %s failed: %s',
					$host->describe(),
					(string) $data['error']
				));
			}

			if (!$host->download($remote, $out)) {
				throw new RuntimeException(\sprintf('%s could not be brought from %s.', $remote, $host->describe()));
			}
		} finally {
			$host->run(\sprintf('rm -rf %s', \escapeshellarg($tmp)));
		}

		if (null === $key) {
			return ProjectState::readManifest($out);
		}

		$env = $host->readFile($root . DS . '.env');

		if (null === $env) {
			\unlink($out);

			throw new RuntimeException(\sprintf('%s/.env could not be read on %s.', $root, $host->describe()));
		}

		return ProjectState::addSecrets($out, $env, $key);
	}

	/**
	 * Takes the archive to a deploy root's server, runs `project import` on its live release, and
	 * writes the secrets into the root's `.env` from here: opened with the key on this machine, so
	 * the key never reaches the server.
	 *
	 * @param list<string> $parts
	 *
	 * @return array<string, mixed>
	 */
	private static function importRemote(
		KliArgs $args,
		string $root,
		string $file,
		array $parts,
		bool $anonymise,
		bool $replace,
		bool $take_connections,
		#[SensitiveParameter]
		?string $key
	): array {
		// Opened first: a wrong key refuses the import before anything is written.
		$env = null === $key ? null : ProjectState::openSecrets($file, $key);

		[$host, $dir, $php] = self::liveRelease($args, $root);
		$on_host            = \array_values(\array_diff($parts, ['secrets']));
		$done               = ProjectState::importReport($parts, $anonymise);

		if (!empty($on_host)) {
			$tmp    = self::hostTempDir($host);
			$remote = $tmp . '/state.tar.gz';

			try {
				if (!$host->upload($file, $remote)) {
					throw new RuntimeException(\sprintf('%s could not be sent to %s.', $file, $host->describe()));
				}

				$data = DeployCmd::askRelease($host, $dir, $php, \sprintf(
					'project import --file=%s --anonymise=%s %s %s',
					\escapeshellarg($remote),
					$anonymise ? 'yes' : 'no',
					$replace ? '--replace' : '',
					\implode(' ', \array_map(static fn (string $p): string => '--' . $p, $on_host))
				));
			} finally {
				$host->run(\sprintf('rm -rf %s', \escapeshellarg($tmp)));
			}

			if (isset($data['error'])) {
				throw new RuntimeException(\sprintf(
					'The import on %s failed: %s',
					$host->describe(),
					(string) $data['error']
				));
			}

			$done = \array_merge($done, $data, ['parts' => $parts]);
		}

		if (null !== $env) {
			self::mergeHostEnv($host, $root . DS . '.env', $env, $take_connections);
			$done['secrets'] = true;
		}

		return $done;
	}

	/**
	 * Writes a copy's secrets into a `.env` of a host, through a file of this machine only its
	 * owner reads; written back in place, so the file keeps its owner and its mode.
	 */
	private static function mergeHostEnv(
		HostInterface $host,
		string $path,
		#[SensitiveParameter]
		string $env,
		bool $take_connections
	): void {
		$local = \sys_get_temp_dir() . DS . Random::fileName('oz-env');
		$here  = new LocalHost();

		try {
			if (!$here->writeSecret($local, $host->readFile($path) ?? '')) {
				throw new RuntimeException(\sprintf('%s could not be written.', $local));
			}

			ProjectState::mergeEnv($local, $env, $take_connections);

			if (!$host->writeFile($path, (string) \file_get_contents($local))) {
				throw new RuntimeException(\sprintf('%s could not be written on %s.', $path, $host->describe()));
			}
		} finally {
			@\unlink($local);
		}
	}

	/**
	 * The host of a deploy root, its live release's project directory, and the PHP that runs it.
	 *
	 * @return array{0: HostInterface, 1: string, 2: string}
	 */
	private static function liveRelease(KliArgs $args, string $root): array
	{
		// A copy takes as long as the data does: no limit, as the migrations of a deploy have none.
		$host    = self::hostFromArgs($args)->withTimeout(0.0);
		$current = ReleaseLayout::currentRelease($root, $host) ?? throw new KliInputException(\sprintf(
			'Nothing is live in %s on %s.',
			$root,
			$host->describe()
		));
		$project = ReleaseLayout::record($root, $current, $host)['project'] ?? '';
		$dir     = ReleaseLayout::currentLink($root) . ('' === $project ? '' : DS . $project);

		return [$host, $dir, Process::hostPhpBinary($host, (string) $args->get('php'))];
	}

	/**
	 * A directory of the host only its user reads, for one archive on its way.
	 */
	private static function hostTempDir(HostInterface $host): string
	{
		$output = '';

		if (0 !== $host->run('umask 077 && mktemp -d', $output) || '' === \trim($output)) {
			throw new RuntimeException(\sprintf('No temporary directory could be made on %s.', $host->describe()));
		}

		return \trim($output);
	}

	/**
	 * The key a copy's secrets are sealed under: the first line of the standard input, so it is in
	 * no argument list, no process table and no shell history.
	 */
	private static function keyFromStdin(): string
	{
		$line = \fgets(\STDIN);

		return false === $line ? '' : \rtrim($line, "\r\n");
	}

	/**
	 * The parts named on the command line.
	 *
	 * @return list<string>
	 */
	private static function partsFromArgs(KliArgs $args): array
	{
		return \array_values(\array_filter(
			ProjectState::PARTS,
			static fn (string $part): bool => (bool) $args->get($part)
		));
	}

	/**
	 * The options choosing the parts of a copy, one per part.
	 */
	private static function partOptions(KliAction $action, string $verb): void
	{
		$action->option('db')
			->description($verb . ' the database.')
			->bool()
			->def(false);
		$action->option('files')
			->description($verb . ' the files: data/, and the files of every storage, an S3 bucket\'s included.')
			->bool()
			->def(false);
		$action->option('secrets')
			->description($verb . ' the .env, sealed under a key of '
				. ProjectState::MIN_KEY_LENGTH
				. ' characters at least read from the standard input; the database and object storage settings are'
				. ' never written over.')
			->bool()
			->def(false);
		$action->option('jobs')
			->description($verb . ' the job queues. An import takes them only when named: a job copied runs again'
				. ' where it is imported, a mail sent twice.')
			->bool()
			->def(false);
		$action->option('sessions')
			->description($verb . ' the sessions. An import takes them only when named: a session copied signs its'
				. ' user in where it is imported.')
			->bool()
			->def(false);
		$action->option('caches')
			->description($verb . ' the cache entries of the key-value stores.')
			->bool()
			->def(false);
	}

	/**
	 * The options reaching a deploy root instead of the project the command runs in.
	 */
	private static function remoteOptions(KliAction $action): void
	{
		$action->option('root')
			->description('A deploy root, whose live release is copied from or into, instead of this project.')
			->string()
			->def('');
		$action->option('php')
			->description('The absolute path of the PHP command line on the host, as for deploy run.')
			->string()
			->def('');
		self::withHostOptions($action);
	}

	/**
	 * Prepares the project for production.
	 *
	 * @throws JsonException
	 */
	private function build(KliArgs $args): void
	{
		Utils::assertProjectLoaded();

		$cli     = $this->getCli();
		$preload = 'classic' === $args->get('mode') && !$args->get('no-preload');

		if ($args->get('clear')) {
			$cli->info(\sprintf('Removed %d compiled files.', ProjectBuilder::clear()));
		}

		if (!$args->get('skip-orm')) {
			$cli->executeString('db build --build-all --class-only');
		}

		// Only in a deploy root: the build directory of a release removed without it (by hand, or by an
		// older prune) is read by nothing. Housekeeping, so a directory it cannot remove is said and
		// not raised: a deploy must not fail over one.
		try {
			$pruned = ProjectBuilder::pruneOrphans();

			if ($pruned > 0) {
				$cli->info(\sprintf('Removed the build output of %d release(s) no longer on disk.', $pruned));
			}
		} catch (Throwable $t) {
			$cli->error(
				'Unable to remove the build output of the releases that are gone: ' . $t->getMessage(),
				true,
				null
			);
		}

		// The same housekeeping for what was built before the output was keyed by release.
		try {
			$pruned = ProjectBuilder::pruneUnkeyed();

			if ($pruned > 0) {
				$cli->info(\sprintf(
					'Removed %d build output(s) made before it was kept per release: no release on disk reads them.',
					$pruned
				));
			}
		} catch (Throwable $t) {
			$cli->error(
				'Unable to remove the build output made before it was kept per release: ' . $t->getMessage(),
				true,
				null
			);
		}

		if (!OZone::inProductionMode()) {
			$cli->info(
				'ENV_MODE is not "production": the production caches are only read in production, and are'
					. ' named after the .env file, so none is compiled.'
			);

			return;
		}

		$preloaded = [];
		$results   = [];
		$short     = [];

		foreach (ProjectBuilder::scopes() as $scope) {
			$report = ProjectBuilder::buildScope($scope);

			// Not a failure: the build answered. But a scope build that printed something while
			// succeeding used to have it thrown away with the process.
			foreach ($report['diagnostics'] as $line) {
				$cli->warn(\sprintf('scope "%s" said: %s', $scope, $line), true, null);
			}

			foreach ($report['preload'] as $file) {
				$preloaded[$file] = true;
			}

			$results[$scope] = [
				'settings_bundles'    => $report['settings_bundles'],
				'settings_sources'    => $report['settings_sources'],
				'settings_failed'     => $report['settings_failed'],
				'route_tables'        => $report['route_tables'],
				'route_tables_failed' => $report['route_tables_failed'],
				'descriptors'         => $report['descriptors'],
			];

			// The counts, and what they were meant to be: a reader cannot judge "2 settings
			// bundles" without knowing the project asked for three.
			$line = \sprintf(
				'scope "%s": %d of %d settings bundles, %d of %d route tables.',
				$scope,
				$report['settings_bundles'],
				$report['settings_sources'],
				$report['route_tables'],
				$report['route_tables'] + \count($report['route_tables_failed'])
			);

			if (
				$report['settings_bundles'] === $report['settings_sources']
				&& !$report['route_tables_failed']
			) {
				$cli->success($line);

				continue;
			}

			$short[] = $scope;

			// Said here and not only in the summary: the reason belongs beside the counts it
			// explains. Unwrapped, the three of them: a path or a class name broken across two
			// lines is one a reader cannot copy and a log nobody can grep.
			$cli->error($line, false, null);

			foreach ($report['settings_failed'] as $source => $reason) {
				$cli->error(\sprintf('   settings source "%s" was not bundled: %s', $source, $reason), false, null);
			}

			foreach ($report['route_tables_failed'] as $file) {
				$cli->error(\sprintf('   route table "%s" could not be written.', $file), false, null);
			}

			// Beside the failure, because this is where it is read: a build that can open no more
			// files reports what it could not read as something it could not compile, which makes the
			// reason above the symptom. Said with the limit this process ran under -- whatever started
			// it decides that, and not the shell anyone checks afterwards.
			$peak  = $report['descriptors']['peak'];
			$limit = $report['descriptors']['limit'];

			if (null !== $peak) {
				$cli->error(\sprintf(
					'   descriptors: held %d at most%s.',
					$peak,
					null === $limit
						? ', with no limit on them'
						: \sprintf(' of the %d this process may open', $limit)
				), false, null);
			}
		}

		ProjectBuilder::writeResult($results);

		$cli->success(\sprintf('class map: %d classes.', ProjectBuilder::writeClassMap()));

		if ($preload) {
			ProjectBuilder::writePreload(\array_keys($preloaded));

			$cli->success(\sprintf(
				'preload script: %d files, %s (point opcache.preload to it, then restart PHP).',
				\count($preloaded),
				ProjectBuilder::preloadFile()
			));
		}

		// Last, so the whole build is reported before the status: what is missing is said scope by
		// scope above, and the class map and the preload list are compiled from this process and
		// are no less correct for a scope having come out short. Failing is the point -- a truncated
		// build used to exit 0, which left a person reading counts off a terminal as the only thing
		// between it and production.
		if ($short) {
			$cli->error(\sprintf(
				'The build is incomplete: %s. Requests will compile what is missing, each paying for'
					. ' it; see the reasons above, then run "oz project build" again.',
				\implode(', ', \array_map(static fn (string $s): string => 'scope "' . $s . '"', $short))
			), true, 1);
		}
	}

	/**
	 * Serve project.
	 *
	 * @throws JsonException
	 */
	private function serve(
		KliArgs $args
	): void {
		Utils::assertProjectLoaded();

		$host          = $args->get('host');
		$port          = $args->get('port');
		$scope_name    = $args->get('scope');
		$doc_root      = $args->get('doc-root');
		$all           = (bool) $args->get('all');
		$cli           = $this->getCli();

		if (null === $port) {
			$port = Utils::getOpenPort([
				8080,
				8888,
				9000,
				2227,
			], $host);
		}

		$sc = $all ? app() : scope($scope_name);
		if (empty($doc_root)) {
			$doc_root = $sc->getDocumentRootDir()->getRoot();
		}

		$names  = $all ? self::scopeNames(app()->getProjectDir()) : [$scope_name];
		$routes = self::serverRoutes($names, $all, $all ? null : $doc_root);

		$sc->getCacheDir()->wf('./server.routes.json', \json_encode([
			'routes' => $routes,
			'mimes'  => Settings::load('oz.map.ext.to.mime'),
		], \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));

		foreach ($routes as $route) {
			$cli->info(\sprintf(
				'Scope "%s": %s%s/ from %s',
				$route['scope'],
				$route['host'] ?? '',
				$route['path'],
				$route['root'],
			));
		}

		$cli->info("Serving project on {$host}:{$port} ...");
		$cli->info("Document root: {$doc_root}");
		$cli->info('Press Ctrl-C to quit.');
		$cli->writeLn();

		$router = OZ_OZONE_DIR . 'server.php';

		$cmd = [
			'-S',
			"{$host}:{$port}",
			'-t',
			$doc_root,
			$router,
		];

		// Write server.json early so that tooling polling for it can detect the
		// server is coming up (port is reserved but php -S has not yet started).
		$server_info = [
			'time'       => \time(),
			'protocol'   => 'http',
			'host'       => $host,
			'port'       => $port,
			'doc_root'   => $doc_root,
			'server_pid' => null,
		];
		$sc->getCacheDir()->wf('./server.json', \json_encode($server_info, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT));

		$process = Process::php($cmd, null, [
			self::SERVER_ROUTES_ENV => $sc->getCacheDir()->resolve('server.routes.json'),
		]);

		$process->enableTtyIfSupported();

		// Start async so we can immediately grab the PID and update server.json.
		$process->start(static function ($type, $data) use ($cli): void {
			$cli->write($data);
		});

		// Update server.json with the php -S PID so tools and tests can kill
		// the inner server process directly when needed (e.g. when the parent
		// oz process is SIGKILLed before it can forward the signal itself).
		$server_info['server_pid'] = $process->getPid();
		$sc->getCacheDir()->wf('./server.json', \json_encode($server_info, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT));

		// Symfony Process isolates child processes in their own process group via
		// setpgid(0,0). This means SIGTERM sent to this oz process does NOT
		// automatically propagate to the php -S child. Register handlers here so
		// that any signal received by this process is forwarded to the child.
		// pcntl_async_signals() ensures delivery even while waiting in wait().
		if (\function_exists('pcntl_async_signals') && \function_exists('pcntl_signal')) {
			\pcntl_async_signals(true);

			$forward = static function () use ($process): void {
				$process->stop(3, \SIGTERM);
			};

			\pcntl_signal(\SIGTERM, $forward);
			\pcntl_signal(\SIGINT, $forward);
		}

		$exit_code = $process->wait();

		// A server that was killed, rather than one that stopped: the signal is forwarded above for
		// what this process is asked to do, so what is left here comes from outside both of them.
		if (null !== ($killed = $process->killedPhrase())) {
			$cli->error(\sprintf('The development server was %s.', $killed), false, null);
		}

		$this->getCli()->terminate($exit_code);
	}

	/**
	 * Creates project backup.
	 *
	 * @throws KliException
	 * @throws KliInputException
	 */
	private function backup(KliArgs $args): void
	{
		$dir               = (string) $args->get('dir');
		$full              = $args->get('full');
		$project_fm        = FS::fromRoot();
		$project_name      = (string) Settings::get('oz.config', 'OZ_PROJECT_NAME');
		$project_name_slug = \strtolower(Str::stringToURLSlug($project_name));
		$backup_name       = Random::fileName('backup-' . $project_name_slug);
		$cli               = $this->getCli();

		if ($project_fm->isSelf($dir) || $project_fm->isParentOf($dir)) {
			throw new KliInputException('You should not backup project to project directory or subdirectory.');
		}
		$cli->info('Copying the required files and directories may take some time ...');

		$target_fm = FS::from($dir);
		$filter    = $project_fm->filter()
			->notIn('./vendor')
			->notName('~^(?:\.git|\.idea|blate_cache|node_modules|debug\.log)$~');

		$target_fm->cd($backup_name, true)
			->cp($project_fm->getRoot(), null, $filter);

		$full && DbCmd::ensureDBBackup($cli, $target_fm);

		$cli
			->success('A backup of your project was created.')
			->writeLn($target_fm->getRoot());
	}

	/**
	 * Creates every scope's state directories, and the symlink its web root follows to reach the
	 * public files; and records the kind of a scope made before kinds were recorded.
	 *
	 * Needed after a clone, and after any deploy that produces a new release directory: the links
	 * are not version-controlled, and the state directories live outside the release.
	 *
	 * The kind is written here because this is what every release and every clone already runs
	 * before anything reads it: a deploy links before it builds (`oz project build` reads the kind of
	 * each scope), so a project upgraded to an OZone that reads the record is given one without a
	 * step of its own, and the record is then the project's to commit.
	 */
	private function link(): void
	{
		Utils::assertProjectLoaded();

		$cli     = $this->getCli();
		$app     = app();
		$project = $app->getProjectDir();
		$names   = self::scopeNames($project);
		$scopes  = \array_merge([ScopeInterface::ROOT_SCOPE], $names);

		foreach ($names as $name) {
			self::recordKind($cli, $project->getRoot(), $name);
		}

		foreach ($scopes as $name) {
			$scope = $app->getScope($name);

			StateLayout::ensure($scope);

			$state  = StateLayout::link($scope);
			$path   = StateLayout::publicLinkPath($scope);
			$target = $scope->getPublicFilesDir()->getRoot();

			match ($state) {
				'ok'       => $cli->info(\sprintf('%s: already linked', $name)),
				'created'  => $cli->success(\sprintf('%s: %s -> %s', $name, $path, $target)),
				'replaced' => $cli->success(\sprintf('%s: re-pointed %s -> %s', $name, $path, $target)),
				'blocked'  => $cli->error(\sprintf(
					'%s: %s exists and is not a symlink; move it into %s, then run this again.',
					$name,
					$path,
					$target
				), true, null),
				default => null,
			};
		}
	}

	/**
	 * Writes the record of a scope's kind when it has none, from what its entry point declares.
	 */
	private static function recordKind(Cli $cli, string $project_dir, string $name): void
	{
		if (null !== ScopeKind::find($project_dir, $name)) {
			return;
		}

		$kind = ScopeKind::fromEntryPoint($project_dir, $name);

		if (null === $kind) {
			$cli->error(\sprintf(
				'%s: no entry point to tell whether it serves the API or the web; write %s'
					. ' with {"kind": "api"} or {"kind": "web"}.',
				$name,
				ScopeKind::recordPath($project_dir, $name)
			), true, null);

			return;
		}

		$kind->write($project_dir, $name);

		$cli->success(\sprintf(
			'%s: recorded as a scope of the %s in %s',
			$name,
			ScopeKind::API === $kind ? 'API' : 'web',
			ScopeKind::recordPath($project_dir, $name)
		));
	}

	/**
	 * What the built-in server's router (`oz/server.php`) routes by: each scope at its path
	 * (`OZ_SCOPE_PATH`), and with `$by_host` at its origin's host, so one server answers them all.
	 *
	 * @param list<string> $names
	 * @param null|string  $root  the document root of a single scope, given on the command line
	 *
	 * @return list<array{scope: string, host: null|string, path: string, root: string}>
	 *
	 * @throws RuntimeException when two scopes would answer at the same host and path
	 */
	private static function serverRoutes(array $names, bool $by_host, ?string $root): array
	{
		$routes = [];
		$seen   = [];

		foreach ($names as $name) {
			$scope = scope($name);

			/** @var array{0: string, 1: string} $read */
			$read = OZone::inScope(
				$scope,
				static fn (): array => [
					(string) Settings::get('oz.request', 'OZ_DEFAULT_ORIGIN'),
					Context::scopePath(),
				],
				true,
			);

			[$origin, $path] = $read;
			$host            = $by_host ? \strtolower((string) \parse_url($origin, \PHP_URL_HOST)) : null;
			$key             = ($host ?? '*') . $path;

			if (isset($seen[$key])) {
				throw new RuntimeException(\sprintf(
					'The scopes "%s" and "%s" are both at %s/: one server cannot tell them apart.',
					$seen[$key],
					$name,
					$key,
				));
			}

			$seen[$key] = $name;
			$routes[]   = [
				'scope' => $name,
				'host'  => $host,
				'path'  => $path,
				'root'  => \rtrim($root ?? $scope->getDocumentRootDir()->getRoot(), '/\\'),
			];
		}

		return $routes;
	}

	/**
	 * The names of the project's sub-scopes, from the `scopes/` directory.
	 *
	 * @return list<string>
	 */
	private static function scopeNames(FilesManager $project): array
	{
		$names = [];
		$root  = $project->resolve('scopes');

		if (!\is_dir($root)) {
			return $names;
		}

		foreach (\scandir($root) ?: [] as $entry) {
			if ('.' !== $entry && '..' !== $entry && \is_dir($root . DS . $entry)) {
				$names[] = $entry;
			}
		}

		return $names;
	}

	/**
	 * Creates new project.
	 *
	 * @throws JsonException
	 */
	private function create(KliArgs $args): void
	{
		$name       = (string) $args->get('name');
		$folder     = (string) $args->get('root-dir');
		$namespace  = (string) $args->get('namespace');
		$class_name = (string) $args->get('class-name');
		$prefix     = \strtoupper((string) $args->get('prefix'));
		$cli        = $this->getCli();
		$origin_url = 'http://localhost';

		if (Utils::isProjectFolder($folder)) {
			$cli->error(
				\sprintf(
					'Folder "%s" already contains an O\'Zone project.',
					$folder
				)
			);
		}

		if (self::NAMESPACE_PLACEHOLDER === $namespace) {
			$namespace = Str::removeSuffix(\strtoupper($class_name), 'APP');

			// when class_name is App
			if (empty($namespace)) {
				$namespace = \strtoupper($prefix);
			}
		}

		$app_class_file = \sprintf('%s.php', $class_name);

		$oz_config  = Templates::compile(
			'oz://~core~/gen/settings.info.blate',
			Settings::genExportInfo('oz.config', [
				'OZ_OZONE_VERSION'          => OZ_OZONE_VERSION,
				'OZ_PROJECT_NAME'           => $name,
				'OZ_PROJECT_NAMESPACE'      => $namespace,
				'OZ_PROJECT_APP_CLASS_NAME' => $class_name,
				'OZ_PROJECT_PREFIX'         => $prefix,
			])
		);
		$oz_request = Templates::compile(
			'oz://~core~/gen/settings.info.blate',
			Settings::genExportInfo('oz.request', [
				'OZ_DEFAULT_ORIGIN' => $origin_url,
			])
		);

		$oz_db = Templates::compile('oz://~core~/gen/project.db.configs.blate', [
			'oz_db_table_prefix' => Random::alpha(Random::int(3, 6)),
		]);

		$dot_env_file         = Templates::compile('oz://~core~/gen/project.env.blate', [
			'OZ_APP_SALT'   => \base64_encode(Keys::newSalt()),
			'OZ_APP_SECRET' => \base64_encode(Keys::newSecret()),
		]);
		$dot_env_example_file = Templates::compile('oz://~core~/gen/project.env.blate', [
			'OZ_APP_SALT'   => \base64_encode(Keys::newSalt()),
			'OZ_APP_SECRET' => \base64_encode(Keys::newSecret()),
		]);

		$inject = [
			'oz_project_namespace'         => $namespace,
			// Whole, not as a key path of the template: a path cannot end a segment with the `\`
			// Composer requires a prefix to end with.
			'oz_project_psr4'              => [$namespace . '\\' => ['app']],
			'oz_project_app_class_name'    => $class_name,
			'oz_install_path'              => \dirname(OZ_OZONE_DIR),
			// OZone's own PHP requirement and platform: a new project resolves what OZone does.
			'oz_php_constraint'            => Requirements::phpConstraint(),
			'oz_php_platform'              => Requirements::phpPlatform(),
		];

		$app_class        = Templates::compile('oz://~core~/gen/app_class.blate', $inject);
		$app_instance     = Templates::compile('oz://~core~/gen/app.blate', $inject);
		$boot_content     = Templates::compile('oz://~core~/gen/boot.blate', $inject);
		$project_composer = Templates::compile('oz://~core~/gen/composer.json.blate', $inject);

		$tpl_folder = Templates::OZ_TEMPLATE_DIR;

		$fm   = FS::from($folder);
		$root = $fm->getRoot();

		$structures = [
			'app'          => [
				'type'     => 'dir',
				'children' => [
					'.htaccess'     => [
						'type'    => 'file',
						'content' => 'deny from all',
					],
					'settings'      => [
						'type'     => 'dir',
						'children' => [
							'oz.config.php'  => [
								'type'    => 'file',
								'content' => $oz_config,
							],
							'oz.request.php' => [
								'type'    => 'file',
								'content' => $oz_request,
							],
							'oz.db.php'      => [
								'type'    => 'file',
								'content' => $oz_db,
							],
						],
					],
					'templates'     => [
						'type'     => 'dir',
						'children' => [
							'.keep' => [
								'type' => 'file',
							],
						],
					],
					'files'         => [
						'type'     => 'dir',
						'children' => [
							'.keep' => [
								'type' => 'file',
							],
						],
					],
					$app_class_file => [
						'type'    => 'file',
						'content' => $app_class,
					],
					'app.php'       => [
						'type'    => 'file',
						'content' => $app_instance,
					],
					'boot.php'      => [
						'type'    => 'file',
						'content' => $boot_content,
					],
				],
			],
			'.env'         => [
				'type'    => 'file',
				'content' => $dot_env_file,
			],
			'.env.example' => [
				'type'    => 'file',
				'content' => $dot_env_example_file,
			],
			'.gitignore'   => [
				'type' => 'file',
				'copy' => $tpl_folder . 'gen/project.gitignore',
			],
		];

		$fm->apply($structures);

		$composer_config_path = $fm->resolve('composer.json');

		if ($fm->filter()
			->exists()
			->check($composer_config_path)
		) {
			$content  = \file_get_contents($composer_config_path);
			$existing = \json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
			$created  = \json_decode($project_composer, true, 512, \JSON_THROW_ON_ERROR);

			// What the project needs and the file does not say yet -- its namespace's autoload above
			// all, without which none of its classes load -- is added; what the file says is kept,
			// in its own order, so its diff shows only what was added.
			$composer_config = \array_replace_recursive($existing, $created, $existing);

			$oz_composer_file = \dirname(OZ_OZONE_DIR) . DS . 'composer.json';
			$oz_composer      = \json_decode(\file_get_contents($oz_composer_file), true, 512, \JSON_THROW_ON_ERROR);
			$oz_package_name  = $oz_composer['name'];

			$composer_config['require'][$oz_package_name] = '^' . OZ_OZONE_VERSION;

			$fm->wf(
				$composer_config_path,
				\json_encode(
					$composer_config,
					\JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES
				)
			);
		} else {
			$fm->wf('composer.json', $project_composer);
		}

		// The state directories, and the symlink the web server follows to the public files. They are
		// created here and never at runtime: a request may not have the rights, and a missing one
		// then means an unmounted volume rather than a fresh project.
		StateLayout::ensureAt($fm, ScopeInterface::ROOT_SCOPE);
		StateLayout::linkAt($fm, ScopeInterface::ROOT_SCOPE, $fm->resolve('public'));

		$cli->success(\sprintf('project "%s" created in "%s".', $name, $root));

		ScopesCmd::addScope($cli, $fm, [
			'api'          => true,
			'name'         => 'api',
			'origin'       => $origin_url,
			'project_name' => $name,
			'namespace'    => $namespace,
			'app_class'    => $class_name,
		]);

		$required = Utils::parseList((string) $args->get('require'));

		if ([] !== $required) {
			self::addPlugins($root, $required, PluginsCmd::passedOn($args));
		}

		if ($args->get('json')) {
			$cli->writeJson([
				'root'       => $root,
				'name'       => $name,
				'namespace'  => $namespace,
				'class_name' => $class_name,
				'next'       => [] === $required ? ['composer update'] : [],
			]);
		}

		if ([] === $required) {
			$cli->info('You need to run:')
				->writeLn("\tcomposer update");
		}
	}

	/**
	 * Installs the packages in the project just created, then adds each one's plugin with the
	 * project's own `oz plugins add` -- its own OZone, which may be another version than the one
	 * creating it -- a package after every listed package it requires.
	 *
	 * @param list<string> $packages
	 * @param list<string> $passed   what followed `--`, handed to each after-create step
	 */
	private static function addPlugins(string $root, array $packages, array $passed): void
	{
		foreach ($packages as $package) {
			if (1 !== \preg_match(PluginsCmd::PACKAGE_NAME_PATTERN, $package)) {
				throw new KliInputException(\sprintf('"%s" is not a Composer package name.', $package));
			}
		}

		$root = \rtrim($root, '/\\') . DS;

		PluginsCmd::runStep(
			new Process(['composer', 'require', ...$packages, '--no-interaction'], $root),
			\sprintf('Installing %s with Composer', \implode(', ', $packages))
		);

		$ordered = PluginPackage::order(\array_map(
			static fn (string $package): PluginPackage => PluginPackage::fromDir(
				$root . 'vendor' . DS . \str_replace('/', DS, $package)
			),
			$packages
		));

		foreach ($ordered as $package) {
			PluginsCmd::runStep(
				Process::php(
					[$root . 'vendor' . DS . 'bin' . DS . 'oz', 'plugins', 'add', $package->name, '--', ...$passed],
					$root
				),
				\sprintf('Adding the plugin of "%s"', $package->name)
			);
		}
	}
}
