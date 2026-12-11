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
use OZONE\Core\Cli\Process;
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

		// Only in a deploy root: the build directory of a release that was pruned is read by nothing
		// and removed by nothing else. Housekeeping, so a directory it cannot remove is said and not
		// raised: a deploy must not fail over one.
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
