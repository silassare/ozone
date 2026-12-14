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

namespace OZONE\Core\Cli\Server;

use InvalidArgumentException;
use Override;
use OZONE\Core\Cli\Process;
use OZONE\Core\Cli\Server\Interfaces\HostInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * Class SshHost.
 *
 * A server reached with the system `ssh` client. OZone stores no key: the client's own configuration,
 * `ssh-agent`, or an identity file given explicitly authenticate. One connection is opened and reused
 * (`ControlMaster`), since a plan asks the host many small questions. A host key seen for the first time
 * is accepted and remembered (`StrictHostKeyChecking=accept-new`); a changed one is refused.
 *
 * What is asked of the host is plain POSIX shell (`test`, `readlink`, `cat`, `id`), so a BusyBox system
 * such as Alpine answers as Debian does. Files travel through the connection's standard input.
 *
 * A user other than root reaches root through `sudo -n` ({@see self::asRoot()}): every command,
 * the file reads and writes included, then runs as `sudo -n sh -c '...'`, and a sudo that would ask
 * for a password fails the command rather than wait for one.
 *
 * `OZ_SSH_COMMAND` replaces the client and its first arguments, as `GIT_SSH_COMMAND` does for git.
 */
final readonly class SshHost implements HostInterface
{
	/**
	 * @param string       $destination `user@host`, or a host of the client's configuration
	 * @param int          $port        the SSH port
	 * @param null|string  $identity    a private key file, instead of the agent's keys
	 * @param float        $timeout     seconds a single command may take; package installs are slow
	 * @param list<string> $options     more `-o Name=value` client options, as `Name=value`
	 * @param bool         $sudo        whether every command runs as root through `sudo -n`
	 */
	public function __construct(
		private string $destination,
		private int $port = 22,
		private ?string $identity = null,
		private float $timeout = 900.0,
		private array $options = [],
		private bool $sudo = false,
	) {
		if ('' === $destination || \str_starts_with($destination, '-')) {
			throw new InvalidArgumentException(\sprintf('Invalid SSH destination: "%s".', $destination));
		}
	}

	/**
	 * Builds a host from `user@host[:port]`.
	 *
	 * @param list<string> $options
	 */
	public static function fromTarget(string $target, ?string $identity = null, array $options = []): self
	{
		$port = 22;

		if (\preg_match('~^(.+):(\d+)$~', $target, $matches)) {
			$target = $matches[1];
			$port   = (int) $matches[2];
		}

		return new self($target, $port, $identity, 900.0, $options);
	}

	#[Override]
	public function withTimeout(float $timeout): static
	{
		return new self($this->destination, $this->port, $this->identity, $timeout, $this->options, $this->sudo);
	}

	/**
	 * This host as root: itself where it signs in as root, the same through `sudo -n` where its user
	 * may run anything with sudo and is asked no password for it, and null otherwise.
	 */
	public function asRoot(): ?self
	{
		if ($this->isRoot()) {
			return $this;
		}

		if (!$this->succeeds('sudo -n true')) {
			return null;
		}

		$root = new self($this->destination, $this->port, $this->identity, $this->timeout, $this->options, true);

		// A sudo limited to some commands answers `true` and refuses the rest.
		return $root->isRoot() ? $root : null;
	}

	/**
	 * The `ssh` command line that runs a shell command on the host.
	 *
	 * @return list<string>
	 */
	public function sshCommand(string $command): array
	{
		if ($this->sudo) {
			$command = 'sudo -n sh -c ' . \escapeshellarg($command);
		}

		return [...$this->clientArgs(true), $this->destination, '--', $command];
	}

	/**
	 * Forwards a port of this machine's loopback to a port the host reaches, which is how a database
	 * listening on the server's own 127.0.0.1 is reached from here: nothing is installed there.
	 *
	 * @param int    $remote_port the port, as the host reaches it
	 * @param string $remote_host the address, as the host reaches it: its own loopback by default
	 */
	public function tunnel(int $remote_port, string $remote_host = '127.0.0.1'): SshTunnel
	{
		return SshTunnel::open(
			fn (int $local_port): array => [
				...self::withFirst($this->clientArgs(false), ['-o', 'LogLevel=INFO']),
				'-N',
				'-o',
				'ExitOnForwardFailure=yes',
				'-L',
				\sprintf('127.0.0.1:%d:%s:%d', $local_port, $remote_host, $remote_port),
				$this->destination,
			],
			$this->describe()
		);
	}

	/**
	 * A command line with options put right after the client's name, ahead of what
	 * `OZ_SSH_COMMAND` adds: `ssh` keeps the first value an option is given.
	 *
	 * A tunnel logs at INFO whatever the caller's level, since that is where the client says a
	 * server refused a forward ({@see SshTunnel::refusal()}); its output is read for that alone.
	 *
	 * @param list<string> $command
	 * @param list<string> $options
	 *
	 * @return list<string>
	 */
	private static function withFirst(array $command, array $options): array
	{
		return [$command[0], ...$options, ...\array_slice($command, 1)];
	}

	/**
	 * The client and its options, before the destination.
	 *
	 * @param bool $shared whether to use the shared connection; a tunnel has its own, so closing it
	 *                     never closes another command's
	 *
	 * @return list<string>
	 */
	private function clientArgs(bool $shared): array
	{
		$args = [
			...self::client(),
			'-p',
			(string) $this->port,
			'-o',
			'BatchMode=yes',
			'-o',
			'StrictHostKeyChecking=accept-new',
			// What ends a command when the network does, and the only thing that does for a step
			// that is deliberately given no time limit ({@see ProvisionStep::$timeout}): the client
			// gives up on a peer that has stopped answering after four unanswered checks, rather
			// than waiting on a connection that is never coming back.
			'-o',
			'ConnectTimeout=15',
			'-o',
			'ServerAliveInterval=15',
			'-o',
			'ServerAliveCountMax=4',
		];

		if ($shared) {
			\array_push(
				$args,
				'-o',
				'ControlMaster=auto',
				'-o',
				'ControlPath=' . self::controlDir() . '/oz-ssh-%C',
				'-o',
				'ControlPersist=60'
			);
		}

		if (null !== $this->identity && '' !== $this->identity) {
			\array_push($args, '-i', $this->identity, '-o', 'IdentitiesOnly=yes');
		}

		foreach ($this->options as $option) {
			\array_push($args, '-o', $option);
		}

		return $args;
	}

	#[Override]
	public function run(string $command, string &$output = ''): int
	{
		[$code, $stdout, $stderr] = $this->exec($command);

		$output = $stdout . $stderr;

		return $code;
	}

	#[Override]
	public function describe(): string
	{
		return 22 === $this->port ? $this->destination : $this->destination . ':' . $this->port;
	}

	#[Override]
	public function isLocal(): bool
	{
		return false;
	}

	#[Override]
	public function hasBinary(string $binary): bool
	{
		return null !== $this->findExecutable([$binary]);
	}

	#[Override]
	public function findExecutable(array $names): ?string
	{
		if ([] === $names) {
			return null;
		}

		// The loop `which` runs, in POSIX shell rather than `command -v`, which also answers a shell
		// builtin, a function or an alias by its name: only a file the host can run is an answer.
		// `set -f` keeps a PATH entry from being taken for a pattern.
		[$code, $stdout] = $this->exec(\sprintf(
			'set -f; IFS=:; for d in $PATH; do [ -n "$d" ] || continue; for n in %s; do'
				. ' if [ -f "$d/$n" ] && [ -x "$d/$n" ]; then printf \'%%s\\n\' "$d/$n"; exit 0; fi;'
				. ' done; done; exit 1',
			\implode(' ', \array_map(\escapeshellarg(...), $names))
		));

		$found = \trim($stdout);

		return 0 === $code && '' !== $found ? $found : null;
	}

	#[Override]
	public function isExecutableFile(string $path): bool
	{
		$quoted = \escapeshellarg($path);

		return $this->succeeds(\sprintf('test -f %s && test -x %s', $quoted, $quoted));
	}

	#[Override]
	public function isRoot(): bool
	{
		return $this->succeeds('[ "$(id -u)" = 0 ]');
	}

	#[Override]
	public function exists(string $path): bool
	{
		return $this->succeeds('test -e ' . \escapeshellarg($path));
	}

	#[Override]
	public function isDir(string $path): bool
	{
		return $this->succeeds('test -d ' . \escapeshellarg($path));
	}

	#[Override]
	public function isLink(string $path): bool
	{
		return $this->succeeds('test -L ' . \escapeshellarg($path));
	}

	#[Override]
	public function readLink(string $path): ?string
	{
		$quoted          = \escapeshellarg($path);
		[$code, $stdout] = $this->exec(\sprintf('test -L %s && readlink %s', $quoted, $quoted));

		return 0 === $code ? \rtrim($stdout, "\n") : null;
	}

	#[Override]
	public function listDirs(string $path): array
	{
		// The glob stays outside the quotes; `[ -d ]` drops the pattern itself when nothing matched.
		[$code, $stdout] = $this->exec(\sprintf(
			'for d in %s/*/; do [ -d "$d" ] && basename "$d"; done; true',
			\escapeshellarg(\rtrim($path, '/'))
		));

		if (0 !== $code) {
			return [];
		}

		$dirs = \array_values(\array_filter(\explode("\n", $stdout), static fn (string $d): bool => '' !== $d));

		\sort($dirs);

		return $dirs;
	}

	#[Override]
	public function readFile(string $path): ?string
	{
		$quoted          = \escapeshellarg($path);
		[$code, $stdout] = $this->exec(\sprintf('test -f %s && cat %s', $quoted, $quoted));

		return 0 === $code ? $stdout : null;
	}

	#[Override]
	public function writeFile(string $path, string $content): bool
	{
		return 0 === $this->exec(self::writeCommand($path), $content)[0];
	}

	#[Override]
	public function writeSecret(string $path, string $content): bool
	{
		$command = \sprintf(
			'umask 077 && mkdir -p %s && rm -f %s && cat > %s && chmod 600 %s',
			\escapeshellarg(\dirname($path)),
			\escapeshellarg($path),
			\escapeshellarg($path),
			\escapeshellarg($path)
		);

		return 0 === $this->exec($command, $content)[0];
	}

	#[Override]
	public function upload(string $local_path, string $path): bool
	{
		$stream = @\fopen($local_path, 'rb');

		if (false === $stream) {
			return false;
		}

		try {
			return 0 === $this->exec(self::writeCommand($path), $stream)[0];
		} finally {
			\fclose($stream);
		}
	}

	#[Override]
	public function download(string $path, string $local_path): bool
	{
		$dir = \dirname($local_path);

		if (!\is_dir($dir) && !@\mkdir($dir, 0o755, true) && !\is_dir($dir)) {
			return false;
		}

		// The client's output goes straight to the file through the shell's redirection: an archive
		// of a project's state can be larger than the memory a captured output would take.
		$process = new Process(
			[
				'sh',
				'-c',
				'f=$1; shift; exec "$@" > "$f"',
				'sh',
				$local_path,
				...$this->sshCommand(\sprintf('test -f %1$s && cat %1$s', \escapeshellarg($path))),
			],
			null,
			null,
			null,
			$this->timeout
		);

		try {
			$process->run();
			$ok = 0 === $process->getExitCode();
		} catch (ProcessTimedOutException) {
			$ok = false;
		}

		if (!$ok && \file_exists($local_path)) {
			@\unlink($local_path);
		}

		return $ok;
	}

	/**
	 * Runs a command on the host.
	 *
	 * @param null|resource|string $input what the command reads on its standard input
	 *
	 * @return array{0: int, 1: string, 2: string} the exit code, stdout and stderr
	 */
	private function exec(string $command, mixed $input = null): array
	{
		$process = new Process($this->sshCommand($command), null, null, $input, $this->timeout);

		// Only the timeout is caught here: an ssh client killed by anything else answers 128 plus the
		// signal through {@see Process::wait()}, and so does a command the host itself killed, which
		// the remote shell reports the same way.
		try {
			$process->run();
			$code = (int) $process->getExitCode();
		} catch (ProcessTimedOutException) {
			// The ssh client is killed here, and the command it started keeps running on the host:
			// nothing of ours is on the other end to stop it, and the session carries no terminal
			// whose closing would signal it. Reported as the code `timeout(1)` uses, so that a
			// plan says which step was cut and what it had printed.
			$code = self::TIMED_OUT;
		}

		return [$code, $process->getOutput(), $process->getErrorOutput()];
	}

	private function succeeds(string $command): bool
	{
		return 0 === $this->exec($command)[0];
	}

	/**
	 * Writes the standard input to a file, creating its directory.
	 */
	private static function writeCommand(string $path): string
	{
		return \sprintf(
			'mkdir -p %s && cat > %s',
			\escapeshellarg(\dirname($path)),
			\escapeshellarg($path)
		);
	}

	/**
	 * The client and its first arguments: `ssh`, or the words of `OZ_SSH_COMMAND` (as git's
	 * `GIT_SSH_COMMAND`: a client configuration, known hosts kept apart, a wrapper). Split on spaces:
	 * no quoting.
	 *
	 * @return list<string>
	 */
	private static function client(): array
	{
		$command = \trim((string) \getenv('OZ_SSH_COMMAND'));

		if ('' === $command) {
			return ['ssh'];
		}

		return \array_values(\array_filter(
			(array) \preg_split('~\s+~', $command),
			static fn ($word): bool => \is_string($word) && '' !== $word
		));
	}

	/**
	 * Where the shared connection's socket lives: a Unix socket path is limited to about 100 bytes, so a
	 * long temporary directory falls back to /tmp.
	 */
	private static function controlDir(): string
	{
		$dir = \rtrim(\sys_get_temp_dir(), '/');

		return \strlen($dir) > 60 ? '/tmp' : $dir;
	}
}
