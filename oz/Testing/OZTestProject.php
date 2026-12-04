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

namespace OZONE\Core\Testing;

use Composer\InstalledVersions;
use JsonException;
use OZONE\Core\Cli\Process;
use OZONE\Core\Scopes\Interfaces\ScopeInterface;
use OZONE\Core\Utils\Env;
use PDO;
use RuntimeException;

/**
 * Helper that manages a throwaway OZone project inside /tmp/_oz_tests_/projects/{name}/, created with
 * the `oz` of the OZone running the tests. OZone's integration suite uses it, and so can a plugin's or
 * an app's: the project resolves its dependencies the way the repository running the tests does.
 *
 * Dependencies:
 *   - Every package of the running repository's graph is pinned to the version its composer.lock
 *     records (a dev branch to its commit): a project installs what the lock says, not whatever a
 *     moving branch points at on the day its cache is built.
 *   - A package the lock resolved from a path repository (a local sibling checkout) is resolved from
 *     the same directory, so unreleased changes are tested together.
 *   - When OZone itself runs the tests, its root is added as a path repository so silassare/ozone
 *     is resolved locally without any download.
 *   - `$repositories` adds path repositories, e.g. the plugin under test (required through `$deps`).
 *
 * Vendor caching:
 *   - A SHA-256 hash is computed from the project's effective require, pins included.
 *   - If /tmp/_oz_tests_/_vendors_cache_/{hash}/ already exists, vendor/ is symlinked there
 *     -- no composer install needed.
 *   - Otherwise composer install runs, the resulting vendor/ is moved to the cache
 *     dir, then symlinked back in. Subsequent projects with the same dep set reuse
 *     the cache instantly.
 *   - A project directory reused from an earlier run (not `$fresh`, or left behind by a run that
 *     was killed) is relinked to the current set's vendor/ whenever its own is another set's --
 *     the running repository's composer.lock moved -- or an install that never finished.
 *
 * Usage:
 *
 *   $proj = OZTestProject::create('my-test');
 *   $proj->useDatabase(DbTestConfig::sqlite($proj->getPath() . '/my_test.sqlite'));
 *   $proj->oz('migrations', 'run')->mustRun();
 *   $proj->destroy();
 */
final class OZTestProject
{
	/** Seconds {@see startServer()} waits for `oz project serve` to write `server.json`. */
	public const float SERVER_JSON_WAIT = 15.0;

	/** Seconds {@see startServer()} then waits for the port to accept a connection. */
	public const float SERVER_PORT_WAIT = 10.0;

	/**
	 * How a settings group's file written by {@see self::setSetting()} starts: what tells it from
	 * the project's own file of the group.
	 */
	private const string SETTINGS_LOADER_MARK
		= "<?php\n\n// A settings group a test set keys of (OZTestProject::setSetting()).";

	/**
	 * What {@see fromProject()} leaves out of the copy at the project's root: its dependencies, its
	 * state, its secrets, and what its tools write.
	 */
	private const array NOT_COPIED = ['vendor', 'data', '.ozone', '.env', 'node_modules', '.git'];

	/** The directory of the suite's stubs ({@see writeFileFromStub()}). */
	private static ?string $stubs_dir = null;

	/** @var int[] PIDs of php -S processes started via startServer(), killed on destroy(). */
	private array $serverPids = [];

	private function __construct(private readonly string $dir) {}

	/**
	 * Sets the directory {@see writeFileFromStub()} loads stubs from, once for the suite.
	 */
	public static function useStubsDir(string $dir): void
	{
		self::$stubs_dir = \rtrim($dir, '/\\');
	}

	/**
	 * Creates a test project in /tmp/_oz_tests_/projects/{name}/ and returns a handle.
	 *
	 * Composer install only runs when the effective dependency set has never
	 * been seen before - otherwise the cached vendor/ directory is symlinked.
	 *
	 * @param string               $name         project directory name (slug)
	 * @param array<string,string> $deps         extra require packages (name -> constraint)
	 * @param bool                 $shared       when true the vendor cache is shared with other projects
	 *                                           that have the same dep set; pass false to isolate vendor
	 *                                           per project name; in most cases tests should set
	 *                                           shared=true so that composer installs are minimized
	 * @param bool                 $fresh        when true, any existing project directory is destroyed
	 *                                           before creating; use when the test must start from a
	 *                                           clean slate on every run (e.g. tests that call
	 *                                           migrations create + run inline)
	 * @param list<string>         $repositories directories added as path repositories (symlinked),
	 *                                           e.g. the package under test
	 *
	 * @throws JsonException
	 */
	public static function create(
		string $name,
		array $deps = [],
		bool $shared = true,
		bool $fresh = false,
		array $repositories = [],
	): static {
		$ozone_root  = self::ozoneRoot();
		$root_dir    = self::rootDir();
		$project_dir = self::projectsDir() . \DIRECTORY_SEPARATOR . $name;

		// Destroy any existing project directory when a clean slate is requested.
		if ($fresh && \is_dir($project_dir)) {
			new self($project_dir)->destroy();
		}

		if (!\is_dir($project_dir)) {
			\mkdir($project_dir, 0o775, true);
		}

		// -- Step 1: scaffold project (idempotent) ----------------------------
		if (!\file_exists($project_dir . \DIRECTORY_SEPARATOR . 'app' . \DIRECTORY_SEPARATOR . 'boot.php')) {
			$namespace = self::toNamespace($name);
			$prefix    = self::toPrefix($name);

			$create = Process::php(
				[
					$ozone_root . \DIRECTORY_SEPARATOR . 'bin' . \DIRECTORY_SEPARATOR . 'oz',
					'project',
					'create',
					"--root-dir={$project_dir}",
					"--name={$name}",
					"--namespace={$namespace}",
					'--class-name=SampleApp',
					"--prefix={$prefix}",
				],
				// not OZone's root: without its own data/ (an installed package has none), `oz` run there
				// refuses to start
				$project_dir,
			);
			$create->mustRun();
		}

		// The services this environment provides, so the project talks to the running Redis / MinIO /
		// ClamAV rather than the defaults. The image ships ext-redis, which makes `OZ_REDIS_ENABLED`
		// default to true, so without this every `oz jobs` / `oz cron` command in a test project
		// dials 127.0.0.1 and fails with "Connection refused".
		//
		// These are keys the generated `.env` does not already have, which `EnvEditor::upset()` used
		// to render as `=value` -- name dropped, file no longer parsing. Fixed upstream in
		// silassare/php-utils; `EnvEditorTest` there covers adding a new key and quoting one.
		$services = ServiceEnv::fromEnvironment();

		if ($services) {
			new self($project_dir)->writeEnv($services);
		}

		// -- Step 2: patch composer.json --------------------------------------
		$composer_file = $project_dir . \DIRECTORY_SEPARATOR . 'composer.json';
		$composer      = \json_decode(
			\file_get_contents($composer_file),
			true,
			512,
			\JSON_THROW_ON_ERROR,
		);

		// Path repositories, added in front of whatever the project template declares rather than
		// replacing it, so these projects resolve the way a real one does.
		$path_repositories = $repositories;

		// When OZone runs the tests, silassare/ozone is resolved from its root (vendor/silassare/ozone
		// will be a symlink to it), in any version: the path repository exports dev-main.
		if ($root_dir === $ozone_root) {
			$path_repositories[]                    = $ozone_root;
			$composer['require']['silassare/ozone'] = '*';
		}

		// The running repository's graph at the versions its composer.lock records. Left to the
		// constraints, a `dev-main` dependency resolves to wherever the branch is when the cache is
		// built, and a cache built earlier keeps an older commit than the lock under the same key.
		foreach (self::lockedPackages($root_dir) as $pkg => [$ver, $path]) {
			$composer['require'][$pkg] = $ver;

			if (null !== $path) {
				$path_repositories[] = $path;
			}
		}

		$composer['repositories'] ??= [];

		foreach (\array_reverse(\array_values(\array_unique($path_repositories))) as $path) {
			\array_unshift($composer['repositories'], [
				'type'    => 'path',
				'url'     => $path,
				'options' => ['symlink' => true],
			]);
		}

		foreach ($deps as $pkg => $ver) {
			$composer['require'][$pkg] = $ver;
		}

		\ksort($composer['require']);

		// The PHP the graph was resolved for, as the running repository pins it: a project scaffolded
		// before a change of PHP minimum would otherwise keep its older pin and refuse the graph.
		$platform = self::platformPhp($root_dir);

		if (null !== $platform) {
			$composer['config']['platform']['php'] = $platform;
		} else {
			unset($composer['config']['platform']['php']);
		}

		// -- Step 3: compute vendor cache hash --------------------------------
		// The require holds the pins: a dependency moving in OZone's composer.lock busts the cache.
		$hash_input = ['require' => $composer['require'] ?? [], 'platform' => $platform];
		if (!$shared) {
			$hash_input['project'] = $name;
		}
		$hash = \hash('sha256', \json_encode($hash_input, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));

		$cache_dir      = self::vendorsCacheDir() . \DIRECTORY_SEPARATOR . $hash;
		$vendor_symlink = $project_dir . \DIRECTORY_SEPARATOR . 'vendor';

		\file_put_contents(
			$composer_file,
			\json_encode($composer, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES),
		);

		// -- Step 4: vendor caching -------------------------------------------
		// A project reused from an earlier run keeps its vendor/ only if it is this dependency set's:
		// after a composer update in OZone the set, so the hash, changed, and the project must follow.
		if (\is_link($vendor_symlink)) {
			if (\readlink($vendor_symlink) !== $cache_dir || !self::isFilledDir($cache_dir)) {
				\unlink($vendor_symlink);
			}
		} elseif (\is_dir($vendor_symlink)) {
			// A vendor/ that is no symlink is the one of an install that never finished.
			new Process(['rm', '-rf', $vendor_symlink])->mustRun();
		}

		if (!\is_link($vendor_symlink)) {
			if (self::isFilledDir($cache_dir)) {
				\symlink($cache_dir, $vendor_symlink);
			} else {
				// The project's own lock would be an earlier set's, which composer would install again.
				$lock_file = $project_dir . \DIRECTORY_SEPARATOR . 'composer.lock';

				if (\is_file($lock_file)) {
					\unlink($lock_file);
				}

				// First time this dep set is seen: install, cache, symlink.
				// Composer install can take several minutes on a cold network - use a generous timeout.
				// --no-dev: sub-projects only run oz CLI commands; dev packages are never needed.
				$install = new Process(
					['composer', 'install', '--no-dev', '--no-interaction', '--no-progress'],
					$project_dir,
					timeout: 300,
				);
				$install->mustRun();

				if (!\is_dir(\dirname($cache_dir))) {
					\mkdir(\dirname($cache_dir), 0o775, true);
				}

				// The cache may hold this dependency set by now: it is shared, and the install above
				// takes minutes. Whoever filled it keeps it and this copy is dropped -- the two hold
				// the same set, since the set is what the directory is named after. An empty
				// directory is a cache an interrupted run left behind, and goes.
				if (self::isFilledDir($cache_dir)) {
					new Process(['rm', '-rf', $vendor_symlink])->mustRun();
				} else {
					if (\is_dir($cache_dir)) {
						\rmdir($cache_dir);
					}

					if (!@\rename($vendor_symlink, $cache_dir)) {
						throw new RuntimeException(\sprintf(
							'Unable to cache the vendor directory of the test project "%s" as "%s".',
							$name,
							$cache_dir
						));
					}
				}

				\symlink($cache_dir, $vendor_symlink);
			}
		}

		return new self($project_dir);
	}

	/**
	 * Copies an existing project into /tmp/_oz_tests_/projects/{name}/ and returns a handle: how an
	 * application's own suite tests its code, settings and schema, where {@see create()} makes a
	 * fresh project for a package's.
	 *
	 * The copy holds the project's sources and settings and never its state or its secrets: its
	 * `vendor/` is linked to the project's own, its `.env` is its `.env.example` (and the services
	 * this environment provides, as {@see create()} writes them), and its state directories and
	 * public links are made by its own `oz project link` in an empty `data/`, as in a volume. Symbolic links inside it are not copied:
	 * they point at the state the copy makes its own.
	 *
	 * @param string $source the project's root, holding its `composer.json` and an installed `vendor/`
	 * @param string $name   the test project's directory name
	 *
	 * @throws RuntimeException when the source is not an installed project
	 */
	public static function fromProject(string $source, string $name, bool $fresh = true): static
	{
		$source      = \rtrim($source, '/\\');
		$vendor      = $source . \DIRECTORY_SEPARATOR . 'vendor';
		$project_dir = self::projectsDir() . \DIRECTORY_SEPARATOR . $name;

		if (!\is_file($source . \DIRECTORY_SEPARATOR . 'composer.json') || !\is_dir($vendor)) {
			throw new RuntimeException(\sprintf('"%s" is not a project with its dependencies installed.', $source));
		}

		if ($fresh && \is_dir($project_dir)) {
			new self($project_dir)->destroy();
		}

		if (!\is_dir($project_dir)) {
			self::copyTree($source, $project_dir, self::NOT_COPIED);
			\symlink(self::realDir($vendor), $project_dir . \DIRECTORY_SEPARATOR . 'vendor');
			// Empty, as a volume is mounted: OZone makes what is inside it and never `data/` itself.
			\mkdir($project_dir . \DIRECTORY_SEPARATOR . 'data');

			$example = $source . \DIRECTORY_SEPARATOR . '.env.example';

			\file_put_contents(
				$project_dir . \DIRECTORY_SEPARATOR . '.env',
				\is_file($example) ? (string) \file_get_contents($example) : '',
			);
		}

		$proj     = new self($project_dir);
		$services = ServiceEnv::fromEnvironment();

		if ($services) {
			$proj->writeEnv($services);
		}

		$proj->oz('project', 'link')->mustRun();

		return $proj;
	}

	/**
	 * Build a Process that runs an oz CLI command inside the test project.
	 *
	 * The process is returned but NOT started - call mustRun() or run() on it.
	 *
	 * @param string ...$args e.g. 'migrations', 'run'
	 */
	public function oz(string ...$args): Process
	{
		return $this->ozIn($this->dir, ...$args);
	}

	/**
	 * Runs `bin/oz` from another working directory, to exercise what a command does outside a
	 * project (or in a different one).
	 *
	 * @param string $cwd     the working directory to run from
	 * @param string ...$args the command arguments
	 */
	public function ozIn(string $cwd, string ...$args): Process
	{
		return Process::php(
			[
				self::ozoneRoot() . \DIRECTORY_SEPARATOR . 'bin' . \DIRECTORY_SEPARATOR . 'oz',
				...$args,
			],
			$cwd,
		);
	}

	/**
	 * Write (or overwrite) key-value pairs in the project .env file.
	 *
	 * Existing keys are updated in-place; new keys are appended.
	 * This is the preferred way to inject DB credentials and similar
	 * runtime config - the generated oz.db.php already reads from .env.
	 *
	 * @param array<string, bool|float|int|string> $values
	 */
	public function writeEnv(array $values): void
	{
		$env_file = $this->dir . \DIRECTORY_SEPARATOR . '.env';

		if (!\is_file($env_file)) {
			\file_put_contents($env_file, '');
		}

		new Env($env_file)->patch($values);
	}

	/**
	 * Overrides one key of a settings group of the test project, at the top level of the group.
	 *
	 * The project's own file of the group is never run here. It is code, and what it returns
	 * depends on where it runs: a generated `oz.db.php` reads `env('OZ_DB_RDBMS', 'mysql')`, which
	 * in this process answers the default and not what the project's `.env` says, so running it
	 * here and writing back what it returned froze the project's database to `mysql` on
	 * `localhost` for every command after.
	 *
	 * So the project's file is kept as it is, beside the group's (`{group}.php.base`), the values
	 * set here are kept in a file of their own (`{group}.php.overrides`, values only), and the
	 * group's file becomes a loader laying the second over the first when the project reads it.
	 * Neither is a group of its own: a settings source reads `.php` files only.
	 *
	 * A group file rewritten since by anything else -- a command writing settings, a test writing
	 * the file -- is the project's file from then on: it becomes the base, and what was set here
	 * before is dropped, as a rewrite always dropped it.
	 *
	 * For most tests, prefer {@see writeEnv()} to inject DB config instead.
	 */
	public function setSetting(string $group, string $key, mixed $value): void
	{
		$dir       = $this->dir . \DIRECTORY_SEPARATOR . 'app' . \DIRECTORY_SEPARATOR . 'settings';
		$file      = $dir . \DIRECTORY_SEPARATOR . $group . '.php';
		$base      = $file . '.base';
		$overrides = $file . '.overrides';

		// A group may sit in a sub-directory (`lang/oz.en`).
		if (!\is_dir(\dirname($file))) {
			\mkdir(\dirname($file), 0o775, true);
		}

		$current = [];

		if (\is_file($file) && \str_starts_with((string) \file_get_contents($file), self::SETTINGS_LOADER_MARK)) {
			$current = \is_file($overrides) ? (require $overrides) : [];

			if (!\is_array($current)) {
				throw new RuntimeException(\sprintf('Settings overrides "%s" do not return an array.', $overrides));
			}
		} elseif (\is_file($file)) {
			\rename($file, $base);
		} elseif (\is_file($base)) {
			// The group's file is gone, so is the project's: the base is not its anymore.
			\unlink($base);
		}

		$current[$key] = $value;

		\file_put_contents(
			$overrides,
			"<?php\n\ndeclare(strict_types=1);\n\nreturn " . \var_export($current, true) . ";\n"
		);

		$name = \basename($file);

		\file_put_contents($file, self::SETTINGS_LOADER_MARK . "\n" . <<<PHP
			// The project's own file of the group is "{$name}.base", the values set over it "{$name}.overrides".

			declare(strict_types=1);

			return \\array_replace(
				\\is_file(__DIR__ . '/{$name}.base') ? (require __DIR__ . '/{$name}.base') : [],
				require __DIR__ . '/{$name}.overrides'
			);

			PHP);
	}

	/**
	 * Points this project at a database of its own on the given server, creating it.
	 *
	 * Two projects of one test class would otherwise share that class's database. They can coexist
	 * there -- their table prefixes are drawn per project, and so are their constraint names -- but
	 * a database each means neither can reach the other's tables at all, and it costs a few
	 * milliseconds per project.
	 *
	 * A SQLite config already names a file of its own and is written through unchanged.
	 *
	 * Returns the config the project is now on, which is **not** the one passed in: a test that
	 * also reaches the database itself has to use the returned one, or it connects to a database
	 * this project never had tables in. Hence `$config = $project->useDatabase($config);`.
	 *
	 * @param DbTestConfig         $config the server to use
	 * @param array<string, mixed> $extra  further env values to write with it
	 *
	 * @return DbTestConfig the config this project is on
	 */
	public function useDatabase(DbTestConfig $config, array $extra = []): DbTestConfig
	{
		if (!$config->isSQLite()) {
			$config = $config->own(\basename($this->dir));
		}

		$this->writeEnv($config->toEnvArray() + $extra);

		return $config;
	}

	/**
	 * This project's table prefix (`OZ_DB_TABLE_PREFIX`), or null when it has no settings file yet.
	 *
	 * `oz project create` draws it at random per project, so it is what tells this project's tables
	 * from those of the test class running beside it in the same database.
	 */
	public function tablePrefix(): ?string
	{
		$file = $this->dir . \DIRECTORY_SEPARATOR . 'app' . \DIRECTORY_SEPARATOR . 'settings'
			. \DIRECTORY_SEPARATOR . 'oz.db.php';

		if (!\is_file($file)) {
			return null;
		}

		$settings = require $file;

		if (!\is_array($settings)) {
			throw new RuntimeException(\sprintf('Settings file "%s" does not return an array.', $file));
		}

		$prefix = $settings['OZ_DB_TABLE_PREFIX'] ?? '';

		if (!\is_string($prefix) || '' === $prefix) {
			// Dropping by prefix is the only thing keeping this project out of its neighbours'
			// tables, so an unusable prefix is said out loud rather than widened to everything.
			throw new RuntimeException(\sprintf('No OZ_DB_TABLE_PREFIX in "%s".', $file));
		}

		return $prefix;
	}

	/**
	 * Absolute path to the test project root directory.
	 */
	public function getPath(): string
	{
		return $this->dir;
	}

	/**
	 * Returns the PHP namespace derived from the project directory name.
	 *
	 * Mirrors the logic used by {@see self::create()} when invoking `oz project create`.
	 */
	public function getNamespace(): string
	{
		return self::toNamespace(\basename($this->dir));
	}

	/**
	 * Writes (or overwrites) a file inside the test project directory.
	 *
	 * The target path is relative to the project root. Parent directories are
	 * created automatically.
	 *
	 * @param string $relativePath relative path inside the project (e.g. 'app/MyClass.php')
	 * @param string $content      file contents to write
	 */
	public function writeFile(string $relativePath, string $content): void
	{
		$full = $this->dir
			. \DIRECTORY_SEPARATOR
			. \ltrim(\str_replace('/', \DIRECTORY_SEPARATOR, $relativePath), \DIRECTORY_SEPARATOR);
		$dir = \dirname($full);

		if (!\is_dir($dir)) {
			\mkdir($dir, 0o775, true);
		}
		\file_put_contents($full, $content);
	}

	/**
	 * Writes a file to the project by loading a stub from the suite's stubs directory
	 * ({@see useStubsDir()}) and replacing `__PLH_KEY__` placeholders with the given values.
	 *
	 * @param string              $stubName      stub filename without the .php extension
	 * @param string              $targetRelPath relative path inside the project (e.g. 'app/Workers/MyWorker.php')
	 * @param array<string,mixed> $placeholders  key => value map; each key is uppercased and wrapped in __PLH_...__
	 */
	public function writeFileFromStub(string $stubName, string $targetRelPath, array $placeholders): void
	{
		if (null === self::$stubs_dir) {
			throw new RuntimeException('No stubs directory: call OZTestProject::useStubsDir() first.');
		}

		$stubFile = self::$stubs_dir . \DIRECTORY_SEPARATOR . $stubName . '.php';
		$content  = (string) \file_get_contents($stubFile);

		foreach ($placeholders as $key => $value) {
			$content = \str_replace('__PLH_' . \strtoupper($key) . '__', (string) $value, $content);
		}

		$this->writeFile($targetRelPath, $content);
	}

	/**
	 * Starts `oz project serve` for the given scope and waits until it accepts connections.
	 *
	 * On a port the system hands out ({@see self::freePort()}), and never the first free one of the
	 * list `oz project serve` falls back on: two tests starting a server at the same moment, in two
	 * processes, both found 8080 free, one of them bound it, and the other's readiness check then
	 * answered for the first one's server -- a test reading another project's pages.
	 *
	 * @param string $scope   the scope name (default 'api')
	 * @param string $host    the host to bind to (default '127.0.0.1')
	 * @param int    $workers how many requests it answers at once (`PHP_CLI_SERVER_WORKERS`): one by
	 *                        default, more to test what concurrent requests do
	 * @param bool   $all     one server for every scope (`--all`), each at its origin's host and its
	 *                        path; `$scope` is then not read
	 *
	 * @return array{0: Process, 1: string, 2: int} [$server_process, $host, $port]
	 *
	 * @throws RuntimeException when the server does not start within the timeout
	 */
	public function startServer(
		string $scope = 'api',
		string $host = '127.0.0.1',
		int $workers = 1,
		bool $all = false,
	): array {
		$port   = self::freePort($host);
		$server = $this->oz(
			'project',
			'serve',
			$all ? '--all' : "--scope={$scope}",
			"--host={$host}",
			"--port={$port}",
		);

		// One server for every scope writes where the project's root scope keeps its cache.
		if ($all) {
			$scope = ScopeInterface::ROOT_SCOPE;
		}

		if ($workers > 1) {
			// Passed explicitly: a child process only inherits what is in $_SERVER or $_ENV.
			$server->setEnv(['PHP_CLI_SERVER_WORKERS' => (string) $workers]);
		}

		// oz project serve writes server.json before binding the port. One left by an earlier server
		// of this scope names that server's port, and the wait below would take it for this one's:
		// it goes before this server starts, so what appears is this server's.
		$server_json = $this->dir . "/.ozone/cache/{$scope}/server.json";

		if (\is_file($server_json)) {
			\unlink($server_json);
		}

		$server->start();

		$wait        = self::SERVER_JSON_WAIT * self::waitScale();
		$deadline    = \microtime(true) + $wait;

		while (!\is_file($server_json) && \microtime(true) < $deadline) {
			if (!$server->isRunning()) {
				throw self::serverGone($server, $scope, 'exited before it wrote server.json');
			}

			\usleep(100_000);
		}

		if (!\is_file($server_json)) {
			throw self::serverGone($server, $scope, \sprintf(
				'did not write server.json within %s seconds',
				\round($wait, 1)
			));
		}

		$info   = \json_decode(\file_get_contents($server_json), true);
		$served = (int) ($info['port'] ?? 0);

		if ($served !== $port) {
			throw self::serverGone($server, $scope, \sprintf(
				'wrote a server.json naming port %d, where it was asked to serve on %d',
				$served,
				$port
			));
		}

		// Poll until the port is actually accepting connections.
		$ready    = false;
		$wait     = self::SERVER_PORT_WAIT * self::waitScale();
		$deadline = \microtime(true) + $wait;

		while (\microtime(true) < $deadline) {
			$sock = @\fsockopen($host, $port, $errno, $errstr, 0.1);
			if (\is_resource($sock)) {
				\fclose($sock);
				$ready = true;

				break;
			}

			if (!$server->isRunning()) {
				throw self::serverGone($server, $scope, \sprintf('exited before it bound port %d', $port));
			}

			\usleep(100_000);
		}

		if (!$ready) {
			throw self::serverGone($server, $scope, \sprintf(
				'did not accept a connection on port %d within %s seconds',
				$port,
				\round($wait, 1)
			));
		}

		// Re-read server.json after the port is confirmed open: at this point
		// oz project serve has already written the server_pid field.
		$live_info  = \json_decode(\file_get_contents($server_json), true);
		$server_pid = (int) ($live_info['server_pid'] ?? 0);
		if ($server_pid > 0) {
			$this->serverPids[] = $server_pid;
		}

		return [$server, $host, $port];
	}

	/**
	 * Delete the test project directory.
	 *
	 * Any php -S processes spawned by {@see startServer()} are killed first so
	 * they do not keep running as orphans after the test process exits.
	 * The vendor/ symlink is unlinked before the recursive delete so the
	 * shared vendor cache directory is not affected.
	 */
	public function destroy(): void
	{
		// Kill any tracked php -S server processes that may have been orphaned
		// when their parent oz process was killed (Symfony Process puts children
		// in their own process group, so they do not die with the parent).
		// SIGTERM is 15 on every POSIX system, and is spelled out rather than used as a constant:
		// `SIGTERM` comes from ext-pcntl, not from the ext-posix that `posix_kill()` belongs to, so
		// guarding on `posix_kill` and then naming the constant threw "Undefined constant" wherever
		// only one of the two was installed.
		$sigterm = \defined('SIGTERM') ? \SIGTERM : 15;

		foreach ($this->serverPids as $pid) {
			if ($pid > 0 && \function_exists('posix_kill') && \posix_kill($pid, 0)) {
				\posix_kill($pid, $sigterm);
			}
		}
		$this->serverPids = [];

		$vendor = $this->dir . \DIRECTORY_SEPARATOR . 'vendor';
		if (\is_link($vendor)) {
			\unlink($vendor);
		}
		new Process(['rm', '-rf', $this->dir])->run();
	}

	/**
	 * Drops this project's tables (MySQL / PostgreSQL), and only this project's.
	 *
	 * Call this before running `oz migrations run` when the project reuses a
	 * shared server-side database.  MySQL enforces globally-unique FK
	 * constraint names within a database (e.g. `fk_oz_users_oz_usernames`),
	 * so leftover tables from a previous project with the same schema cause
	 * "Duplicate foreign key constraint name" errors.
	 *
	 * Scoped to `OZ_DB_TABLE_PREFIX`, which `oz project create` draws at random per project: every
	 * test class on a server driver shares one database, so dropping whatever that database holds
	 * takes the tables of the classes running beside this one with it, and they fail on tables that
	 * were there a moment ago.
	 *
	 * No-op for SQLite (each SQLite test already uses a unique file).
	 */
	public function cleanDb(): void
	{
		$env_file = $this->dir . \DIRECTORY_SEPARATOR . '.env';
		if (!\is_file($env_file)) {
			return;
		}

		$env   = new Env($env_file);
		$rdbms = (string) ($env->get('OZ_DB_RDBMS') ?? 'sqlite');

		if ('sqlite' === $rdbms) {
			return; // SQLite uses a unique file per test class / run.
		}

		$prefix = $this->tablePrefix();

		if (null === $prefix) {
			return; // Not scaffolded yet: it has no tables of its own to drop.
		}

		$host = (string) ($env->get('OZ_DB_HOST') ?? '127.0.0.1');
		$name = (string) ($env->get('OZ_DB_NAME') ?? '');
		$user = (string) ($env->get('OZ_DB_USER') ?? '');
		$pass = (string) ($env->get('OZ_DB_PASS') ?? '');

		if ('mysql' === $rdbms) {
			$port = (int) ($env->get('OZ_DB_PORT') ?? 3306);
			$pdo  = new PDO(
				"mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
				$user,
				$pass,
				[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
			);
			$pdo->exec('SET foreign_key_checks = 0');
			$tables = $pdo->query(
				'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
			)->fetchAll(PDO::FETCH_COLUMN);
			foreach (self::ownTables($tables, $prefix) as $table) {
				$pdo->exec("DROP TABLE IF EXISTS `{$table}`");
			}
			$pdo->exec('SET foreign_key_checks = 1');
		} elseif ('postgresql' === $rdbms) {
			$port = (int) ($env->get('OZ_DB_PORT') ?? 5432);
			$pdo  = new PDO(
				"pgsql:host={$host};port={$port};dbname={$name}",
				$user,
				$pass,
				[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
			);
			// Drop each table individually with CASCADE to avoid exceeding
			// max_locks_per_transaction that DROP SCHEMA CASCADE would require.
			$tables = $pdo->query(
				"SELECT tablename FROM pg_tables WHERE schemaname = 'public'"
			)->fetchAll(PDO::FETCH_COLUMN);
			foreach (self::ownTables($tables, $prefix) as $table) {
				$quoted = '"' . \str_replace('"', '""', $table) . '"';
				$pdo->exec("DROP TABLE IF EXISTS {$quoted} CASCADE");
			}
		}
	}

	/**
	 * A port free now, as the system hands one out: bound on port 0, read, and let go.
	 *
	 * The system gives each such bind a port no other bind holds, so two processes asking at once
	 * get two ports, where scanning a list for the first free one gives both the same.
	 */
	private static function freePort(string $host): int
	{
		$socket = @\stream_socket_server("tcp://{$host}:0", $errno, $errstr);

		if (false === $socket) {
			throw new RuntimeException(\sprintf('No port to serve on at %s: %s', $host, $errstr));
		}

		$name = (string) \stream_socket_get_name($socket, false);

		\fclose($socket);

		return (int) \substr($name, (int) \strrpos($name, ':') + 1);
	}

	/**
	 * What {@see startServer()}'s two waits are multiplied by: `OZ_TEST_SERVER_WAIT_SCALE`, 1 by
	 * default.
	 *
	 * Both are generous on an idle machine and have been reached on a loaded one: a suite that
	 * starts containers of its own competes with them for the disk, and one that was loading a virus
	 * scanner's signature database behind the run reached them twice. A machine that needs longer
	 * says so here instead of in a patch to this file, and a value of zero or less is read as 1.
	 */
	private static function waitScale(): float
	{
		$scale = (float) (\getenv('OZ_TEST_SERVER_WAIT_SCALE') ?: '1');

		return $scale > 0 ? $scale : 1.0;
	}

	/**
	 * The failure of a server that did not come up, with whatever its process printed.
	 *
	 * `oz project serve` says why it is not serving -- a port already taken, a project that does not
	 * boot -- and reading its output only once it is stopped is what makes the reason part of the
	 * failure: a wait of its own length used to be the whole report, whatever had happened.
	 */
	private static function serverGone(Process $server, string $scope, string $what): RuntimeException
	{
		$server->stop(0);

		$printed = \trim($server->getOutput() . \PHP_EOL . $server->getErrorOutput());

		return new RuntimeException(\sprintf(
			'oz project serve (scope=%s) %s.%s',
			$scope,
			$what,
			'' === $printed ? ' It printed nothing.' : \PHP_EOL . $printed
		));
	}

	/**
	 * Whether a directory exists and holds something.
	 *
	 * An empty one is not a cached dependency set: it is what an interrupted run left behind, and
	 * symlinking a project's `vendor/` at it would give the project no dependencies at all.
	 */
	private static function isFilledDir(string $path): bool
	{
		return \is_dir($path) && [] !== \array_diff((array) \scandir($path), ['.', '..']);
	}

	/**
	 * Absolute path to the root of the OZone package running the tests: oz/Testing/ -> oz/ -> root.
	 */
	private static function ozoneRoot(): string
	{
		return self::realDir(\dirname(__DIR__, 2));
	}

	/**
	 * Absolute path to the root package of the process: OZone itself, or the plugin or app whose suite
	 * runs.
	 */
	private static function rootDir(): string
	{
		return self::realDir(InstalledVersions::getRootPackage()['install_path']);
	}

	/**
	 * The real path of an existing directory.
	 */
	private static function realDir(string $dir): string
	{
		$real = \realpath($dir);

		if (false === $real) {
			throw new RuntimeException(\sprintf('Directory "%s" does not exist.', $dir));
		}

		return $real;
	}

	/**
	 * The `config.platform.php` of a repository's `composer.json`, null when it has none.
	 */
	private static function platformPhp(string $root_dir): ?string
	{
		$file = $root_dir . \DIRECTORY_SEPARATOR . 'composer.json';

		if (!\is_file($file)) {
			return null;
		}

		try {
			$data = \json_decode((string) \file_get_contents($file), true, 512, \JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			return null;
		}

		$php = \is_array($data) ? ($data['config']['platform']['php'] ?? null) : null;

		return \is_string($php) ? $php : null;
	}

	/**
	 * The packages of the root package's runtime graph, each at the version its composer.lock records:
	 * the exact version of a release, the commit of a branch (`dev-main#<ref>`, which the package's
	 * branch alias keeps satisfying the root's own constraints). A package installed from a path
	 * repository keeps its version and gives its directory, to be resolved from there again.
	 *
	 * @return array<string, array{0: string, 1: null|string}> package name -> [constraint, path]
	 *
	 * @throws JsonException
	 */
	private static function lockedPackages(string $root_dir): array
	{
		$lock_file = $root_dir . \DIRECTORY_SEPARATOR . 'composer.lock';

		if (!\is_readable($lock_file)) {
			return [];
		}

		$lock = \json_decode((string) \file_get_contents($lock_file), true, 512, \JSON_THROW_ON_ERROR);
		$pins = [];

		foreach ($lock['packages'] ?? [] as $package) {
			$version = $package['version'];

			if ('path' === ($package['dist']['type'] ?? null)) {
				$url = (string) $package['dist']['url'];
				$dir = \str_starts_with($url, '/') ? $url : $root_dir . \DIRECTORY_SEPARATOR . $url;

				$pins[$package['name']] = [$version, self::realDir($dir)];

				continue;
			}

			$ref = $package['source']['reference'] ?? $package['dist']['reference'] ?? null;

			$pins[$package['name']] = [
				\str_starts_with($version, 'dev-') && null !== $ref ? $version . '#' . $ref : $version,
				null,
			];
		}

		return $pins;
	}

	/**
	 * /tmp/_oz_tests_/_vendors_cache_/.
	 */
	private static function vendorsCacheDir(): string
	{
		return '/tmp/_oz_tests_/_vendors_cache_';
	}

	/**
	 * /tmp/_oz_tests_/projects/.
	 */
	private static function projectsDir(): string
	{
		return '/tmp/_oz_tests_/projects';
	}

	/**
	 * Copies a directory's files and directories, symbolic links left out, and the names in `$skip`
	 * left out at its top level.
	 *
	 * @param list<string> $skip
	 */
	private static function copyTree(string $from, string $to, array $skip = []): void
	{
		if (!\is_dir($to) && !\mkdir($to, 0o775, true) && !\is_dir($to)) {
			throw new RuntimeException(\sprintf('Unable to create the directory "%s".', $to));
		}

		foreach (\array_diff((array) \scandir($from), ['.', '..', ...$skip]) as $entry) {
			$path   = $from . \DIRECTORY_SEPARATOR . $entry;
			$target = $to . \DIRECTORY_SEPARATOR . $entry;

			if (\is_link($path)) {
				continue;
			}

			if (\is_dir($path)) {
				self::copyTree($path, $target);
			} elseif (!\copy($path, $target)) {
				throw new RuntimeException(\sprintf('Unable to copy "%s" to "%s".', $path, $target));
			}
		}
	}

	/**
	 * Derives a PHP namespace from a project slug (e.g. "my-test" -> "MyTest").
	 */
	private static function toNamespace(string $name): string
	{
		return (string) \preg_replace('/[^a-zA-Z0-9]/', '', \ucwords(\str_replace(['-', '_'], ' ', $name)));
	}

	/**
	 * The tables of a project, out of everything a shared database holds.
	 *
	 * @param list<mixed> $tables
	 *
	 * @return list<string>
	 */
	private static function ownTables(array $tables, string $prefix): array
	{
		$own = [];

		foreach ($tables as $table) {
			$table = (string) $table;

			if (\str_starts_with($table, $prefix . '_')) {
				$own[] = $table;
			}
		}

		return $own;
	}

	/**
	 * Derives a 2-char uppercase project prefix from a project slug.
	 */
	private static function toPrefix(string $name): string
	{
		$alpha = \preg_replace('/[^a-zA-Z]/', '', $name);

		return \strtoupper(\substr($alpha ?: 'OZ', 0, 2));
	}
}
