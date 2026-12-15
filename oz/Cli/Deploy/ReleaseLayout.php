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
use OZONE\Core\Cli\Server\Interfaces\HostInterface;
use OZONE\Core\Cli\Server\LocalHost;

/**
 * Class ReleaseLayout.
 *
 * Where an atomic deployment puts things.
 *
 * ```
 * {root}/
 *   releases/20260912181500/   one checkout, never written to again once live, with its record
 *                              (`.oz-release.json`: where its code came from, and when)
 *   current -> releases/...    the symlink the web server and the workers follow
 *   data/                      state, shared by every release and never inside one
 *   .ozone/                    caches, logs and build output, likewise
 *   .env                       the secrets, which are not in the repository
 * ```
 *
 * The state directories living **beside** the releases rather than inside one is the whole point:
 * a release is disposable, the state is not. Each release reaches them through symlinks, which is
 * also why nothing may store an absolute path -- a path captured in one release is wrong in the
 * next.
 */
final class ReleaseLayout
{
	public const string RELEASES = 'releases';
	public const string CURRENT  = 'current';

	/** The file in a release that says where its code came from ({@see self::record()}). */
	public const string RECORD = '.oz-release.json';

	/**
	 * The directory of the deploy root that keeps the database backups taken before each release's
	 * migrations, one per release: beside the releases and never in one, so pruning a release's code
	 * is not what decides whether its backup is kept.
	 */
	public const string BACKUPS = 'backups';

	/** The pattern of a release named by number, as `v42`. */
	public const string NUMBERED_PATTERN = '~^v([1-9][0-9]*)$~';

	/**
	 * The directories a release links to instead of holding.
	 *
	 * @return list<string>
	 */
	public static function sharedDirs(): array
	{
		return ['data', '.ozone'];
	}

	/**
	 * The files a release links to instead of holding.
	 *
	 * `.env` is deliberately not in the repository -- it holds the salt, the secret and the database
	 * password -- so a fresh checkout has none and cannot boot. It belongs beside the releases, put
	 * there once by the operator, and linked into each one.
	 *
	 * @return list<string>
	 */
	public static function sharedFiles(): array
	{
		return ['.env'];
	}

	/**
	 * The shared files a deploy root is missing.
	 *
	 * @return list<string>
	 */
	public static function missingSharedFiles(string $root, ?HostInterface $host = null): array
	{
		$host ??= new LocalHost();
		$missing = [];

		foreach (self::sharedFiles() as $file) {
			if (!$host->exists(\rtrim($root, DS) . DS . $file)) {
				$missing[] = $file;
			}
		}

		return $missing;
	}

	/**
	 * A release name from a time: sortable, and readable in an `ls`.
	 */
	public static function releaseName(?int $time = null): string
	{
		return \gmdate('YmdHis', $time ?? \time());
	}

	/**
	 * The releases directory of a deploy root.
	 */
	public static function releasesDir(string $root): string
	{
		return \rtrim($root, DS) . DS . self::RELEASES;
	}

	/**
	 * The path of one release.
	 */
	public static function releaseDir(string $root, string $name): string
	{
		return self::releasesDir($root) . DS . $name;
	}

	/**
	 * The `current` symlink of a deploy root.
	 */
	public static function currentLink(string $root): string
	{
		return \rtrim($root, DS) . DS . self::CURRENT;
	}

	/**
	 * The release `current` points at, or null when there is none yet.
	 */
	public static function currentRelease(string $root, ?HostInterface $host = null): ?string
	{
		$target = ($host ?? new LocalHost())->readLink(self::currentLink($root));

		if (null === $target) {
			return null;
		}

		$name = \basename($target);

		return '' === $name ? null : $name;
	}

	/**
	 * The releases of a deploy root, oldest first.
	 *
	 * The order is natural, so `v10` comes after `v9`: a name sorted as text would put it first,
	 * and the previous release, the prune and the rollback would all pick the wrong one.
	 * A time name has fixed-width numbers, which sort the same either way.
	 *
	 * @return list<string>
	 */
	public static function releases(string $root, ?HostInterface $host = null): array
	{
		$releases = ($host ?? new LocalHost())->listDirs(self::releasesDir($root));

		\sort($releases, \SORT_NATURAL);

		return $releases;
	}

	/**
	 * The release before the current one, which is what a rollback goes back to.
	 */
	public static function previousRelease(string $root, ?HostInterface $host = null): ?string
	{
		$releases = self::releases($root, $host);
		$current  = self::currentRelease($root, $host);

		if (null === $current) {
			return null;
		}

		$index = \array_search($current, $releases, true);

		if (false === $index || 0 === $index) {
			return null;
		}

		return $releases[$index - 1];
	}

	/**
	 * The database backup a release takes before its migrations.
	 */
	public static function backupFile(string $root, string $name): string
	{
		return \rtrim($root, DS) . DS . self::BACKUPS . DS . $name . '.dump';
	}

	/**
	 * The log a run of `oz deploy run` keeps of a release, in the deploy root's logs (`oz deploy logs`).
	 */
	public static function logFile(string $root, string $name): string
	{
		return InstanceLayout::path($root, InstanceLayout::LOGS, 'deploy-' . $name . '.log');
	}

	/**
	 * The name the next release takes where releases are numbered (`v1`, `v2`, ...): one more than the
	 * highest number, `v1` for a root with no release, and null where a release is named otherwise
	 * (by time, the default), since there is then no numbering to continue.
	 *
	 * @param list<string> $releases
	 */
	public static function nextNumbered(array $releases): ?string
	{
		$max = 0;

		foreach ($releases as $release) {
			if (1 !== \preg_match(self::NUMBERED_PATTERN, $release, $m)) {
				return null;
			}

			$max = \max($max, (int) $m[1]);
		}

		return 'v' . ($max + 1);
	}

	/**
	 * Adds fields to a release's record, or changes them.
	 *
	 * @param array<string, mixed> $fields
	 *
	 * @return bool whether it was written
	 */
	public static function updateRecord(string $root, string $name, array $fields, ?HostInterface $host = null): bool
	{
		$host ??= new LocalHost();
		$file    = self::recordFile($root, $name);
		$content = $host->readFile($file);
		$data    = null === $content ? null : \json_decode($content, true);

		if (!\is_array($data)) {
			return false;
		}

		return $host->writeFile($file, \json_encode(
			\array_merge($data, $fields),
			\JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR
		));
	}

	/**
	 * The record of one release.
	 */
	public static function recordFile(string $root, string $name): string
	{
		return self::releaseDir($root, $name) . DS . self::RECORD;
	}

	/**
	 * Where a release's code came from and when it was made, as `oz deploy run` wrote it; null for a
	 * release made before releases had a record, or whose record cannot be read.
	 *
	 * A field a release made before it existed is null; `backup` is false where the record predates
	 * backups, so a reader can tell "no backup was taken" (null: no migrations ran) from "this
	 * release does not say".
	 *
	 * @return null|array{
	 *     release: string,
	 *     source: string,
	 *     ref: null|string,
	 *     commit: null|string,
	 *     project: string,
	 *     made_at: int,
	 *     note: null|string,
	 *     backup: false|null|string,
	 *     log: null|string,
	 *     duration: null|float,
	 *     steps: null|list<array{name: string, duration: float}>,
	 *     failed_step: null|string,
	 *     rolled_back_at: null|int,
	 *     rolled_back_to: null|string,
	 *     rollback_failed: null|array{step: string, output: string}
	 * }
	 */
	public static function record(string $root, string $name, ?HostInterface $host = null): ?array
	{
		$content = ($host ?? new LocalHost())->readFile(self::recordFile($root, $name));
		$data    = null === $content ? null : \json_decode($content, true);

		if (!\is_array($data) || !isset($data['source'], $data['made_at']) || !\is_string($data['source'])) {
			return null;
		}

		$text = static fn (mixed $value): ?string => \is_string($value) && '' !== $value ? $value : null;

		return [
			'release' => $name,
			'source'  => $data['source'],
			'ref'     => $text($data['ref'] ?? null),
			'commit'  => $text($data['commit'] ?? null),
			'project' => \is_string($data['project'] ?? null) ? $data['project'] : '',
			'made_at' => (int) $data['made_at'],
			'note'    => $text($data['note'] ?? null),
			'backup'  => \array_key_exists('backup', $data) ? $text($data['backup']) : false,
			'log'     => $text($data['log'] ?? null),
			'duration' => \is_int($data['duration'] ?? null) || \is_float($data['duration'] ?? null)
				? (float) $data['duration'] : null,
			'steps'   => \is_array($data['steps'] ?? null) ? \array_values(\array_map(
				static fn (mixed $s): array => [
					'name'     => \is_array($s) ? (string) ($s['name'] ?? '') : '',
					'duration' => \is_array($s) ? (float) ($s['duration'] ?? 0) : 0.0,
				],
				$data['steps']
			)) : null,
			'failed_step'    => $text($data['failed_step'] ?? null),
			'rolled_back_at' => \is_int($data['rolled_back_at'] ?? null) ? $data['rolled_back_at'] : null,
			'rolled_back_to' => $text($data['rolled_back_to'] ?? null),
			// A rollback after a failure that did not complete: its step, and what it said.
			'rollback_failed' => \is_array($failed = $data['rollback_failed'] ?? null)
				&& \is_string($failed['step'] ?? null)
				? ['step' => $failed['step'], 'output' => \is_string($failed['output'] ?? null) ? $failed['output'] : '']
				: null,
		];
	}

	/**
	 * The directory of the OZone project in a release: the release itself, or the directory inside it
	 * a deploy was given (`oz deploy run --project`).
	 *
	 * @param string $release the release's directory
	 * @param string $project the project's directory inside it, relative; empty for the release itself
	 */
	public static function projectDir(string $release, string $project): string
	{
		return '' === $project ? $release : $release . DS . $project;
	}

	/**
	 * Where a project directory sits in a deploy root, as {@see self::projectDir()} puts it: the deploy
	 * root, the release, and the project's directory inside the release (empty for the release
	 * itself). Null for a project of its own, outside any deploy root.
	 *
	 * Read from the path alone: the nearest directory above the project whose parent is a deploy
	 * root's {@see self::RELEASES} is the release.
	 *
	 * @param string $project a project directory, as a real path
	 *
	 * @return null|array{root: string, release: string, project: string}
	 */
	public static function locate(string $project): ?array
	{
		$dir  = \rtrim($project, '/\\');
		$path = [];

		while ('' !== $dir && \dirname($dir) !== $dir) {
			$parent = \dirname($dir);

			if (self::RELEASES === \basename($parent) && self::isDeployRoot($root = \dirname($parent))) {
				return [
					'root'    => $root,
					'release' => \basename($dir),
					'project' => \implode(DS, \array_reverse($path)),
				];
			}

			$path[] = \basename($dir);
			$dir    = $parent;
		}

		return null;
	}

	/**
	 * Whether a deploy root has the shape this expects.
	 */
	public static function isDeployRoot(string $root, ?HostInterface $host = null): bool
	{
		return ($host ?? new LocalHost())->isDir(self::releasesDir($root));
	}
}
