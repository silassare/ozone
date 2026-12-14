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
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Utils\Random;

/**
 * Class DistArchive.
 *
 * A prebuilt tree packed for `oz deploy run --dist`: the tree as it is, dependencies included, with
 * what is never a release's left out -- the repository's `.git`, and in the OZone project the state
 * and the secrets a release links to instead of holding ({@see ReleaseLayout::sharedDirs()},
 * {@see ReleaseLayout::sharedFiles()}). A `.env` lying in the tree is the machine's that built it:
 * leaving it out means it never travels to a server at all.
 *
 * What is left out is chosen here, as the list of members handed to `tar`, rather than with `tar`'s
 * own exclusion patterns, which GNU tar and bsdtar match differently.
 */
final class DistArchive
{
	/**
	 * The members of the archive, relative to the tree, sorted: every entry of the tree, except what
	 * is left out. The directories on the way to the project are entered, so what is left out of the
	 * project is left out and nothing beside it is.
	 *
	 * @param string $dir     the tree, absolute
	 * @param string $project the OZone project inside it, relative; the tree itself when empty
	 *
	 * @return list<string>
	 *
	 * @throws RuntimeException when the tree or the project in it is not a directory
	 */
	public static function members(string $dir, string $project = ''): array
	{
		$dir      = \rtrim($dir, DS);
		$segments = '' === $project ? [] : \explode('/', $project);
		$prefix   = '';
		$members  = [];

		if (!\is_dir($dir)) {
			throw new RuntimeException(\sprintf('The tree to deploy, %s, is not a directory.', $dir));
		}

		while (true) {
			$at      = '' === $prefix ? $dir : $dir . DS . \rtrim($prefix, '/');
			$next    = \array_shift($segments);
			$entries = \is_dir($at) ? \scandir($at) : false;

			if (false === $entries) {
				throw new RuntimeException(\sprintf('The project directory %s is not in the tree to deploy.', $at));
			}

			foreach ($entries as $entry) {
				if ('.' === $entry || '..' === $entry || $entry === $next) {
					continue;
				}

				if ('' === $prefix && '.git' === $entry) {
					continue;
				}

				if (null === $next && self::isLeftOutOfProject($entry)) {
					continue;
				}

				$members[] = $prefix . $entry;
			}

			if (null === $next) {
				break;
			}

			$prefix .= $next . '/';
		}

		\sort($members);

		return $members;
	}

	/**
	 * Packs a tree into a gzipped tar archive in the system's temporary directory, and answers its
	 * path: the caller removes it.
	 *
	 * @param string $dir     the tree, absolute
	 * @param string $project the OZone project inside it, relative; the tree itself when empty
	 *
	 * @throws RuntimeException when `tar` fails
	 */
	public static function pack(string $dir, string $project = ''): string
	{
		$members = self::members($dir, $project);
		$file    = \sys_get_temp_dir() . DS . Random::fileName('oz-dist') . '.tar.gz';
		$process = new Process(['tar', '-czf', $file, '-C', $dir, '--', ...$members], null, null, null, 1800.0);

		$process->run();

		if (!$process->isSuccessful()) {
			if (\is_file($file)) {
				\unlink($file);
			}

			throw new RuntimeException(\sprintf(
				'Unable to pack %s: %s',
				$dir,
				\trim(\substr($process->getErrorOutput() . $process->getOutput(), -2000))
			));
		}

		return $file;
	}

	/**
	 * Whether an entry of the project's own directory is left out of a release.
	 */
	private static function isLeftOutOfProject(string $entry): bool
	{
		return \in_array($entry, ReleaseLayout::sharedDirs(), true)
			|| \in_array($entry, ReleaseLayout::sharedFiles(), true);
	}
}
