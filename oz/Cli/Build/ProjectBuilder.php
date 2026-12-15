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

namespace OZONE\Core\Cli\Build;

use JsonException;
use OZONE\Core\App\InstanceLayout;
use OZONE\Core\Cli\Deploy\ReleaseLayout;
use OZONE\Core\Cli\Process;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\FS\FilesManager;
use OZONE\Core\Loader\ClassLoader;
use OZONE\Core\OZone;
use Throwable;

/**
 * Prepares a project for production (`oz project build`).
 *
 * Compiles ahead what requests would otherwise compile at first use -- the compiled `.env`, the
 * settings bundles and the route tables of each scope ({@see ScopeBuilder}) -- then the class map
 * and, for a server that bootstraps for each request, the preload list.
 *
 * All of it goes under `.ozone/build/` and is named after the release (the project directory):
 * `.ozone/` is shared by the releases of an `oz deploy` root, and a release must never read what
 * another compiled.
 *
 * @internal
 */
final class ProjectBuilder
{
	/**
	 * What the last build of this release compiled, in that release's build directory.
	 */
	private const string RESULT_FILE = 'build.php';

	/**
	 * What a deployment made directly under `build/` before build output was keyed by release
	 * ({@see self::pruneUnkeyed()}).
	 */
	private const array UNKEYED_DIRS = [
		InstanceLayout::BUILD_ENV,
		InstanceLayout::BUILD_SETTINGS,
		InstanceLayout::BUILD_ROUTES,
		InstanceLayout::BUILD_PLUGINS,
	];

	/**
	 * The scopes of the project: its `scopes/{name}` directories.
	 *
	 * @return list<string>
	 */
	public static function scopes(): array
	{
		$scopes = [];

		foreach (\glob(OZ_PROJECT_DIR . 'scopes' . DS . '*', \GLOB_ONLYDIR) ?: [] as $dir) {
			$scopes[] = \basename($dir);
		}

		\sort($scopes);

		return $scopes;
	}

	/**
	 * Builds a scope, in a process of its own.
	 *
	 * `diagnostics` holds what that process printed besides its report, stdout and stderr together.
	 * A build that succeeds while printing something used to say nothing at all: PHP writes a startup
	 * warning, or one raised while no error handler of ours is installed, to one of those two streams,
	 * and dropping them left the last error at shutdown as the only trace, without the line that says
	 * why.
	 *
	 * A process that was killed rather than ended says the same way what it managed to print, in the
	 * failure: {@see Process::killedPhrase()}.
	 *
	 * @return array{
	 *     scope: string,
	 *     production: bool,
	 *     settings_bundles: int,
	 *     settings_sources: int,
	 *     settings_failed: array<string, string>,
	 *     route_tables: int,
	 *     route_tables_failed: list<string>,
	 *     preload: list<string>,
	 *     descriptors: array{peak: null|int, limit: null|int, hard: null|int},
	 *     diagnostics: list<string>,
	 * }
	 *
	 * @throws JsonException
	 */
	public static function buildScope(string $scope): array
	{
		// No deadline of its own: a deploy step is bounded by the host that runs it, and a build
		// started by hand is interrupted by hand.
		$process = Process::php([__DIR__ . DS . 'scope_build.php', $scope], OZ_PROJECT_DIR);

		$process->run();

		$lines = \preg_split('~\R~', \trim($process->getOutput())) ?: [];
		$last  = (string) \array_last($lines);

		if (null !== ($killed = $process->killedPhrase())) {
			throw new RuntimeException(\sprintf(
				'Building the scope "%s" was %s. Nothing of OZone runs in a process that is killed -- no'
					. ' error handler, no shutdown function -- so the reason is not in its output and is'
					. ' named where the kernel says it ("journalctl -k", "dmesg"), with the library it'
					. ' faulted in. %s',
				$scope,
				$killed,
				$process->saidBeforeItDied()
			), [
				'_scope'  => $scope,
				'_signal' => $process->killedBy(),
				'_said'   => self::diagnostics($lines, $process->getErrorOutput()),
			]);
		}

		if (!$process->isSuccessful() || !\str_starts_with($last, '{')) {
			throw new RuntimeException(\sprintf(
				'Building the scope "%s" failed: %s',
				$scope,
				\trim($process->getErrorOutput() . \PHP_EOL . $process->getOutput())
			));
		}

		/**
		 * @var array{
		 *     scope: string,
		 *     production: bool,
		 *     settings_bundles: int,
		 *     settings_sources: int,
		 *     settings_failed: array<string, string>,
		 *     route_tables: int,
		 *     route_tables_failed: list<string>,
		 *     preload: list<string>,
		 *     descriptors: array{peak: null|int, limit: null|int, hard: null|int},
		 * } $report
		 */
		$report = \json_decode($last, true, 512, \JSON_THROW_ON_ERROR);

		// the report is the last line of stdout; whatever came before it, the process had to say
		\array_pop($lines);

		$report['diagnostics'] = self::diagnostics($lines, $process->getErrorOutput());

		return $report;
	}

	/**
	 * Writes what the build compiled for this release, scope by scope ({@see result()}).
	 *
	 * The counts a build prints scroll past, and the only reader of them was a person who had to
	 * know what they should be. Written down, `oz doctor check` reads them instead, and a release
	 * whose build came out short is a failing check rather than a paragraph in a deploy document.
	 *
	 * @param array<string, array{
	 *     settings_bundles: int,
	 *     settings_sources: int,
	 *     settings_failed: array<string, string>,
	 *     route_tables: int,
	 *     route_tables_failed: list<string>,
	 *     descriptors: array{peak: null|int, limit: null|int, hard: null|int},
	 * }> $scopes what each scope compiled, by scope name
	 */
	public static function writeResult(array $scopes): void
	{
		self::write(self::resultFile(), 'return ' . \var_export([
			'ozone'  => OZ_OZONE_VERSION,
			'time'   => \time(),
			'scopes' => $scopes,
		], true) . ';');
	}

	/**
	 * What the last build of this release compiled, as it wrote it ({@see writeResult()}): null when
	 * this release has no build result, and when the file holds something else.
	 *
	 * @return null|array{
	 *     ozone: string,
	 *     time: int,
	 *     scopes: array<string, array{
	 *         settings_bundles: int,
	 *         settings_sources: int,
	 *         settings_failed: array<string, string>,
	 *         route_tables: int,
	 *         route_tables_failed: list<string>,
	 *         descriptors?: array{peak: null|int, limit: null|int, hard: null|int},
	 *     }>,
	 * }
	 */
	public static function result(): ?array
	{
		$file = self::resultFile();

		if (!\is_file($file)) {
			return null;
		}

		try {
			/** @var mixed $result */
			$result = include $file;
		} catch (Throwable) {
			// `oz doctor check` reads this, and a file it cannot read must not be the thing that
			// stops the command whose job is to report what is wrong.
			return null;
		}

		if (!\is_array($result) || !\is_array($result['scopes'] ?? null)) {
			return null;
		}

		/**
		 * @var array{
		 *     ozone: string,
		 *     time: int,
		 *     scopes: array<string, array{
		 *         settings_bundles: int,
		 *         settings_sources: int,
		 *         settings_failed: array<string, string>,
		 *         route_tables: int,
		 *         route_tables_failed: list<string>,
		 *         descriptors?: array{peak: null|int, limit: null|int, hard: null|int},
		 *     }>,
		 * } $result
		 */
		return $result;
	}

	/**
	 * The file holding what the last build of this release compiled.
	 */
	public static function resultFile(): string
	{
		return InstanceLayout::releaseBuildPath(self::root(), self::RESULT_FILE);
	}

	/**
	 * Writes the class map of this release ({@see OZone::classMapFile()}): the classes of the
	 * namespaces OZone's class loader knows, the generated ORM classes included.
	 *
	 * @return int the classes mapped
	 */
	public static function writeClassMap(): int
	{
		ClassLoader::resolveLazyNamespaces();

		$map = ClassLoader::mapNamespaces();

		self::write(OZone::classMapFile(), 'return ' . \var_export($map, true) . ';');

		return \count($map);
	}

	/**
	 * How many classes were added, moved or removed since the class map of this release was written,
	 * or null when it has none.
	 */
	public static function classMapDrift(): ?int
	{
		$file = OZone::classMapFile();

		if (!\is_file($file)) {
			return null;
		}

		$built = (array) include $file;

		ClassLoader::resolveLazyNamespaces();

		$now = ClassLoader::mapNamespaces();

		return \count(\array_diff_assoc($now, $built)) + \count(\array_diff_key($built, $now));
	}

	/**
	 * Writes the preload list of this release -- the class files given, parents first -- and the
	 * script `opcache.preload` points to ({@see preloadStub()}).
	 *
	 * @param list<string> $files
	 */
	public static function writePreload(array $files): void
	{
		self::write(self::preloadListFor(self::root()), 'return ' . \var_export($files, true) . ';');
		self::write(self::preloadFile(), self::preloadStub());
	}

	/**
	 * The script `opcache.preload` points to: the same for every release.
	 */
	public static function preloadFile(): string
	{
		return InstanceLayout::preloadScriptPath(self::root());
	}

	/**
	 * The file listing what a release preloads, in that release's build directory.
	 *
	 * @param string $root the release: the real path of its project directory
	 */
	public static function preloadListFor(string $root): string
	{
		return InstanceLayout::releaseBuildPath($root, 'preload.php');
	}

	/**
	 * How the preload list of this release compares with the files it lists: how many it lists, and
	 * how many of them are gone or changed since it was written. Null when it has none.
	 *
	 * @return null|array{files: int, missing: int, changed: int}
	 */
	public static function preloadDrift(): ?array
	{
		$list = self::preloadListFor(self::root());

		if (!\is_file($list)) {
			return null;
		}

		$built   = (int) \filemtime($list);
		$files   = 0;
		$missing = 0;
		$changed = 0;

		foreach ((array) include $list as $file) {
			if (!\is_string($file)) {
				continue;
			}

			++$files;

			if (!\is_file($file)) {
				++$missing;
			} elseif (\filemtime($file) > $built) {
				++$changed;
			}
		}

		return ['files' => $files, 'missing' => $missing, 'changed' => $changed];
	}

	/**
	 * The code of the script `opcache.preload` points to.
	 *
	 * `.ozone/` is shared by the releases of an `oz deploy` root, so it holds a preload list per
	 * release, and the script picks one when PHP starts: that of the release `current` points to,
	 * or of the project itself outside a deploy root. A release that failed before going live is
	 * never preloaded, and a rollback preloads the release it went back to once PHP restarts. Files
	 * gone since (a pruned release) are skipped.
	 */
	public static function preloadStub(): string
	{
		return \sprintf(
			<<<'PHP'
				// Generated by `oz project build`: what opcache.preload points to. Compiles the class files a
				// request of the live release loads, once, when PHP starts: preloaded code only changes when PHP
				// restarts, so restart it after a build.

				$base = \dirname(__DIR__);
				$live = \is_link($base . '/%s') && \is_dir($base . '/%s') ? \realpath($base . '/%s') : false;
				$root = false === $live ? $base : $live;
				$list = __DIR__ . '/%s/' . \hash('%s', $root) . '/preload.php';

				if (\is_file($list)) {
					foreach ((array) require $list as $file) {
						if (\is_string($file) && \is_file($file)) {
							\opcache_compile_file($file);
						}
					}
				}
				PHP,
			ReleaseLayout::CURRENT,
			ReleaseLayout::RELEASES,
			ReleaseLayout::CURRENT,
			InstanceLayout::BUILD,
			InstanceLayout::RELEASE_KEY_HASH
		);
	}

	/**
	 * Removes what builds and requests compiled: the next ones compile it again.
	 *
	 * This release's build directory and nothing else: never `.ozone/cache/`, which holds what
	 * requests filled on demand and which no build wrote, and never another release's, which this
	 * one has no business touching -- a live release whose compiled settings and class map were
	 * removed under it recompiles them mid-request, and the window where the file is gone is a
	 * window where it fails.
	 *
	 * The generated ORM classes are left alone although a build writes them, because nothing
	 * regenerates them on demand: `oz db build` does, and a request that needs a missing one only
	 * fails. The preload script stays too, since PHP refuses to start when `opcache.preload` points
	 * to nothing.
	 *
	 * @return int the files removed
	 */
	public static function clear(): int
	{
		$build = InstanceLayout::releaseBuildPath(self::root()) . DS;
		$files = [
			...\glob($build . InstanceLayout::BUILD_ENV . DS . '*.php') ?: [],
			...\glob($build . InstanceLayout::BUILD_SETTINGS . DS . '*.php') ?: [],
			...\glob($build . 'classmap.*.php') ?: [],
			...\glob($build . InstanceLayout::BUILD_ROUTES . DS . '*' . DS . '*.php') ?: [],
		];

		if (\is_file($list = self::preloadListFor(self::root()))) {
			$files[] = $list;
		}

		// What was compiled is going: the record of it would describe nothing.
		if (\is_file($result = self::resultFile())) {
			$files[] = $result;
		}

		foreach ($files as $file) {
			\unlink($file);
		}

		return \count($files);
	}

	/**
	 * Removes the build directories of releases that are gone.
	 *
	 * Only in a deploy root, where `.ozone/` is shared. The deploy's prune step removes a release's
	 * build directory with the release; this collects what it could not see: a release removed by
	 * hand, or by an OZone whose prune left the build directory behind. What a release still on disk
	 * compiled is kept, whatever state that release is in -- it may be the live one, or the one a
	 * rollback goes back to -- and anything in `build/` that is not a release directory is left to
	 * {@see self::pruneUnkeyed()}.
	 *
	 * @param null|string $root the release to prune around, this one by default
	 *
	 * @return int the directories removed
	 */
	public static function pruneOrphans(?string $root = null): int
	{
		$root   = null === $root ? self::root() : (\realpath($root) ?: $root);
		$deploy = self::deployRootOf($root);

		if (null === $deploy) {
			return 0;
		}

		$keep = self::releaseKeys($deploy);

		// Whatever this build is for, even a release directory not listed yet.
		$keep[InstanceLayout::releaseKey($root)] = true;

		$build   = InstanceLayout::buildPath($root);
		$orphans = [];

		foreach (\glob($build . DS . '*', \GLOB_ONLYDIR) ?: [] as $path) {
			$name = \basename($path);

			if (!isset($keep[$name]) && \preg_match('#^[0-9a-f]{32}$#', $name)) {
				$orphans[] = $name;
			}
		}

		if (!$orphans) {
			return 0;
		}

		$fm = new FilesManager($build);

		foreach ($orphans as $name) {
			$fm->rmdir($name);
		}

		return \count($orphans);
	}

	/**
	 * Removes what a deployment made before build output was keyed by release, once no release on
	 * disk can read it.
	 *
	 * That output sits directly under `build/` ({@see self::UNKEYED_DIRS}, `classmap.*.php`,
	 * `preload.*.php`), and a release running an OZone of that time reads it, the live one or the one
	 * a rollback goes back to. A release runs the keyed layout when its own build directory exists:
	 * every OZone that keys the output writes that directory at the release's first `oz` command that
	 * reaches the database, the `orm` step of a deploy, and no older one ever wrote it. A release
	 * without one -- one of that time, or one that failed before its `orm` step -- keeps the output
	 * there, which errs on the side of keeping it.
	 *
	 * @param null|string $root the release to prune around, this one by default
	 *
	 * @return int the directories and files removed
	 */
	public static function pruneUnkeyed(?string $root = null): int
	{
		$root   = null === $root ? self::root() : (\realpath($root) ?: $root);
		$deploy = self::deployRootOf($root);

		if (null === $deploy) {
			return 0;
		}

		$build = InstanceLayout::buildPath($root);

		foreach (\array_keys(self::releaseKeys($deploy)) as $key) {
			if (!\is_dir($build . DS . $key)) {
				return 0;
			}
		}

		$fm      = new FilesManager($build);
		$removed = 0;

		foreach (self::UNKEYED_DIRS as $name) {
			if (\is_dir($build . DS . $name) && !\is_link($build . DS . $name)) {
				$fm->rmdir($name);
				++$removed;
			}
		}

		$files = [...\glob($build . DS . 'classmap.*.php') ?: [], ...\glob($build . DS . 'preload.*.php') ?: []];

		foreach ($files as $file) {
			if (\is_file($file)) {
				$fm->rm(\basename($file));
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * The deploy root a release sits in, as `{deploy root}/releases/{name}`; null for a project of its
	 * own, which owns the whole of `build/`.
	 */
	private static function deployRootOf(string $root): ?string
	{
		$dir = \dirname(\rtrim($root, '/\\'));

		if (ReleaseLayout::RELEASES !== \basename($dir) || !ReleaseLayout::isDeployRoot($deploy = \dirname($dir))) {
			return null;
		}

		return $deploy;
	}

	/**
	 * The build directory names of the releases on disk in a deploy root.
	 *
	 * @return array<string, true>
	 */
	private static function releaseKeys(string $deploy): array
	{
		$keys = [];

		foreach (ReleaseLayout::releases($deploy) as $release) {
			$keys[InstanceLayout::releaseKey(ReleaseLayout::releaseDir($deploy, $release))] = true;
		}

		return $keys;
	}

	/**
	 * The lines a scope build printed that are not its report.
	 *
	 * @param list<string> $out stdout without its last line, the report
	 * @param string       $err stderr
	 *
	 * @return list<string>
	 */
	private static function diagnostics(array $out, string $err): array
	{
		$kept = [];

		foreach ([...$out, ...(\preg_split('~\R~', $err) ?: [])] as $line) {
			$line = \trim($line);

			if ('' !== $line) {
				$kept[] = $line;
			}
		}

		return $kept;
	}

	/**
	 * The release: the real path of the application's project directory, as the preload script finds
	 * it from its own.
	 */
	private static function root(): string
	{
		$root = \rtrim(app()->getProjectDir()->getRoot(), '/\\');

		return \realpath($root) ?: $root;
	}

	private static function write(string $file, string $code): void
	{
		$dir = \dirname($file);

		if (!\is_dir($dir) && !\mkdir($dir, 0o775, true) && !\is_dir($dir)) {
			throw new RuntimeException(\sprintf('Unable to create the directory "%s".', $dir));
		}

		new FilesManager($dir)->writeAtomic(\basename($file), '<?php' . \PHP_EOL . \PHP_EOL . $code . \PHP_EOL);
	}
}
