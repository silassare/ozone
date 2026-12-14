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
	 * @return list<string>
	 */
	public static function releases(string $root, ?HostInterface $host = null): array
	{
		return ($host ?? new LocalHost())->listDirs(self::releasesDir($root));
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
	 * @return null|array{
	 *     release: string,
	 *     source: string,
	 *     ref: null|string,
	 *     commit: null|string,
	 *     project: string,
	 *     made_at: int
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
		];
	}

	/**
	 * Whether a deploy root has the shape this expects.
	 */
	public static function isDeployRoot(string $root, ?HostInterface $host = null): bool
	{
		return ($host ?? new LocalHost())->isDir(self::releasesDir($root));
	}
}
