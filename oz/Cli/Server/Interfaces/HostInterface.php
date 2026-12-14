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

namespace OZONE\Core\Cli\Server\Interfaces;

use OZONE\Core\Cli\Server\LocalHost;
use OZONE\Core\Cli\Server\SshHost;

/**
 * Interface HostInterface.
 *
 * The machine `oz server provision` and `oz deploy` act on: this one ({@see LocalHost}) or a server
 * reached over SSH ({@see SshHost}). Everything they run or read on the target goes through it -- the
 * commands, the package manager and binaries it has, the provision manifest, the deploy root's layout --
 * so nothing of the machine running `oz` leaks into what is done to the target.
 *
 * Paths are the target's (POSIX, absolute).
 */
interface HostInterface extends ShellRunnerInterface
{
	/**
	 * The host, for a person to read: "this machine", or the SSH destination.
	 */
	public function describe(): string;

	/**
	 * Whether the host is the machine running `oz`.
	 */
	public function isLocal(): bool;

	/**
	 * Whether an executable file of that name is on the host's PATH: {@see findExecutable()}.
	 */
	public function hasBinary(string $binary): bool;

	/**
	 * The first executable file named one of `$names` on the host's PATH, as an absolute path of the
	 * host; null when there is none. The directories in PATH order, and in each the names in the
	 * order given, so a name is preferred over another only within a directory. A directory, or a
	 * file that cannot be run, is never an answer.
	 *
	 * @param list<string> $names
	 */
	public function findExecutable(array $names): ?string;

	/**
	 * Whether a path is a file the host can run (a symbolic link is followed).
	 */
	public function isExecutableFile(string $path): bool;

	/**
	 * Whether commands run as root on the host.
	 */
	public function isRoot(): bool;

	/**
	 * Whether a path exists (a symbolic link is followed).
	 */
	public function exists(string $path): bool;

	/**
	 * Whether a path is a directory (a symbolic link is followed).
	 */
	public function isDir(string $path): bool;

	/**
	 * Whether a path is a symbolic link.
	 */
	public function isLink(string $path): bool;

	/**
	 * The target of a symbolic link, as written; null when the path is no link.
	 */
	public function readLink(string $path): ?string;

	/**
	 * The names of the directories directly inside a directory, sorted; empty when there is none.
	 *
	 * @return list<string>
	 */
	public function listDirs(string $path): array;

	/**
	 * The content of a file; null when it does not exist or cannot be read.
	 */
	public function readFile(string $path): ?string;

	/**
	 * Writes a file, creating its directory; false on failure.
	 */
	public function writeFile(string $path, string $content): bool;

	/**
	 * Writes a file only its owner may read (`0600` from its creation, never wider), creating its
	 * directory; false on failure. For a secret a tool on the host reads, such as an API token:
	 * the content travels as the file's content and never as an argument of a command.
	 */
	public function writeSecret(string $path, string $content): bool;

	/**
	 * Copies a file of the machine running `oz` to the host, creating the directory; false on failure.
	 */
	public function upload(string $local_path, string $path): bool;

	/**
	 * Copies a file of the host to the machine running `oz`, creating the directory; false on
	 * failure, and then nothing is left at `$local_path`. The file is streamed, never held whole.
	 */
	public function download(string $path, string $local_path): bool;
}
