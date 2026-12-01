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

namespace OZONE\Core\Programs;

use OZONE\Core\App\InstanceLayout;
use OZONE\Core\App\Settings;
use OZONE\Core\Cli\Process;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Programs\Enums\ProgramMode;
use OZONE\Core\Scopes\StateLayout;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * Class Program.
 *
 * A program the project names in `oz.programs` and PHP hands a request to: what a server written in
 * PHP does not do itself -- drawing with the code a front end is written in, checking what only that
 * code can -- runs there, so the judgement stays in the code whose tests pin it.
 *
 * One exchange in both modes, so a program's own code is the same whichever runs it: one JSON request
 * in, one JSON object out and nothing else, a failure being no answer at all. Spawned, the request is
 * the standard input and a non-zero exit is the failure; long-lived, the request is written on a
 * connection to its Unix socket, PHP closes its side, and a connection closed with nothing on it is
 * the failure. An answer of another shape is refused rather than read as well as possible.
 */
final readonly class Program
{
	public const string SETTINGS_GROUP = 'oz.programs';

	/**
	 * The environment variable a long-lived program reads the path of its socket from.
	 */
	public const string SOCKET_ENV = 'OZ_PROGRAM_SOCKET';

	/**
	 * The longest socket path Linux accepts: `sun_path` is 108 bytes, its terminating NUL included.
	 */
	public const int SOCKET_PATH_MAX = 107;

	/**
	 * @param string       $name    the program's name in `OZ_PROGRAMS`
	 * @param list<string> $command the program and its arguments
	 * @param ProgramMode  $mode    how it runs
	 * @param float        $timeout seconds a call is given
	 * @param string       $dir     the directory it runs from: the project's
	 */
	public function __construct(
		public string $name,
		public array $command,
		public ProgramMode $mode,
		public float $timeout,
		public string $dir,
	) {
		if (!\preg_match(StateLayout::SLUG_PATTERN, $name)) {
			throw new RuntimeException(\sprintf(
				'A program\'s name must be a slug: lowercase letters, digits and dashes, starting and'
					. ' ending with a letter or a digit. "%s" is not one.',
				$name
			));
		}

		if ([] === $command) {
			throw new RuntimeException(\sprintf('The program "%s" has no command.', $name));
		}

		if ($timeout <= 0) {
			throw new RuntimeException(\sprintf('The program "%s" must be given more than 0 seconds.', $name));
		}
	}

	/**
	 * The program declared under this name.
	 *
	 * @throws RuntimeException when none is, or its entry is not one
	 */
	public static function get(string $name): self
	{
		return self::find($name) ?? throw new RuntimeException(\sprintf(
			'No program "%s" is declared in "%s" (OZ_PROGRAMS).',
			$name,
			self::SETTINGS_GROUP
		));
	}

	/**
	 * The program declared under this name, or null where none is.
	 *
	 * @throws RuntimeException when its entry is not one
	 */
	public static function find(string $name): ?self
	{
		$declared = Settings::get(self::SETTINGS_GROUP, 'OZ_PROGRAMS', []);

		if (!\is_array($declared) || !\array_key_exists($name, $declared)) {
			return null;
		}

		return self::fromEntry($name, $declared[$name]);
	}

	/**
	 * Every declared program.
	 *
	 * @return list<self>
	 *
	 * @throws RuntimeException when an entry is not one
	 */
	public static function all(): array
	{
		$declared = Settings::get(self::SETTINGS_GROUP, 'OZ_PROGRAMS', []);
		$programs = [];

		foreach (\is_array($declared) ? $declared : [] as $name => $entry) {
			$programs[] = self::fromEntry((string) $name, $entry);
		}

		return $programs;
	}

	/**
	 * A program from its entry in `OZ_PROGRAMS`: what is left out of it read from the group.
	 *
	 * @throws RuntimeException when the entry is not one
	 */
	public static function fromEntry(string $name, mixed $entry): self
	{
		$fault = static fn (string $why): RuntimeException => new RuntimeException(\sprintf(
			'The program "%s" in "%s" (OZ_PROGRAMS) %s.',
			$name,
			self::SETTINGS_GROUP,
			$why
		));

		if (!\is_array($entry)) {
			throw $fault('is not an entry: give it a `command`, and a `mode` or a `timeout` if needed');
		}

		$command = $entry['command'] ?? null;

		if (!\is_array($command) || !\array_is_list($command) || [] === $command) {
			throw $fault('needs a `command`: the program and its arguments, as a list');
		}

		$parts = [];

		foreach ($command as $part) {
			if (!\is_string($part) || '' === $part) {
				throw $fault('has a `command` part that is not a non-empty string');
			}

			$parts[] = $part;
		}

		$mode_name = $entry['mode']
			?? Settings::get(self::SETTINGS_GROUP, 'OZ_PROGRAMS_MODE', ProgramMode::SPAWN->value);
		$mode      = \is_string($mode_name) ? ProgramMode::tryFrom($mode_name) : null;

		if (null === $mode) {
			throw $fault(\sprintf(
				'runs in a mode that is neither `%s` nor `%s`',
				ProgramMode::SPAWN->value,
				ProgramMode::SERVICE->value
			));
		}

		$timeout = $entry['timeout'] ?? Settings::get(self::SETTINGS_GROUP, 'OZ_PROGRAMS_TIMEOUT', 60);

		if (!\is_int($timeout) && !\is_float($timeout)) {
			throw $fault('has a `timeout` that is not a number of seconds');
		}

		return new self($name, $parts, $mode, (float) $timeout, app()->getProjectDir()->getRoot());
	}

	/**
	 * The socket a long-lived program listens on: `.ozone/run/{name}.sock`, shared by the releases.
	 * Its directory is made by whatever starts the program, not here: a call has nothing to listen in.
	 *
	 * @throws RuntimeException when the path is longer than a socket's can be
	 */
	public function socketPath(): string
	{
		$path = InstanceLayout::path($this->dir, InstanceLayout::RUN, $this->name . '.sock');

		if (\strlen($path) > self::SOCKET_PATH_MAX) {
			throw new RuntimeException(\sprintf(
				'The socket of the program "%s" would be %s, %d bytes, and a socket path holds %d at most:'
					. ' give the program a shorter name, or the project a shorter path.',
				$this->name,
				$path,
				\strlen($path),
				self::SOCKET_PATH_MAX
			));
		}

		return $path;
	}

	/**
	 * Hands the program a request and answers what it answered.
	 *
	 * @param string $request the request, as JSON
	 *
	 * @throws RuntimeException when it fails, does not answer in time, or answers no JSON object
	 */
	public function call(string $request): ProgramAnswer
	{
		return ProgramMode::SERVICE === $this->mode ? $this->callService($request) : $this->callSpawned($request);
	}

	/**
	 * A process for this call.
	 *
	 * @throws RuntimeException
	 */
	private function callSpawned(string $request): ProgramAnswer
	{
		$process = new Process($this->command, $this->dir, null, $request, $this->timeout);

		try {
			$process->run();
		} catch (ProcessTimedOutException) {
			throw $this->lateFailure();
		}

		$spoke = \trim($process->getErrorOutput());
		$said  = '' === $spoke ? [] : \array_values(\preg_split('~\R~', $spoke) ?: []);

		if (!$process->isSuccessful()) {
			throw new RuntimeException(
				\sprintf('%s ended with %s.', $this->describe(), (string) $process->getExitCode()),
				['said' => $spoke, 'killed' => $process->killedPhrase()],
			);
		}

		return new ProgramAnswer($this->decode($process->getOutput()), $said);
	}

	/**
	 * A connection to the long-lived process.
	 *
	 * @throws RuntimeException
	 */
	private function callService(string $request): ProgramAnswer
	{
		$socket   = $this->socketPath();
		$deadline = \hrtime(true) + (int) ($this->timeout * 1e9);
		$errno    = 0;
		$errstr   = '';
		$stream   = @\stream_socket_client('unix://' . $socket, $errno, $errstr, $this->timeout);

		if (false === $stream) {
			throw new RuntimeException(
				\sprintf(
					'%s is a long-lived program and nothing answers on %s: is its service running?',
					$this->describe(),
					$socket
				),
				['error' => $errstr],
			);
		}

		try {
			$written = 0;
			$length  = \strlen($request);

			while ($written < $length) {
				$this->waitFor($stream, $deadline);

				$sent = @\fwrite($stream, \substr($request, $written));

				if (false === $sent || 0 === $sent) {
					throw new RuntimeException(\sprintf(
						'%s closed the connection before reading the request.',
						$this->describe()
					));
				}

				$written += $sent;
			}

			\stream_socket_shutdown($stream, \STREAM_SHUT_WR);

			$answer = '';

			while (!\feof($stream)) {
				$this->waitFor($stream, $deadline);

				$chunk = \fread($stream, 65536);

				// A read that waited for what was left of the call is the deadline, not an end.
				if (\stream_get_meta_data($stream)['timed_out']) {
					throw $this->lateFailure();
				}

				if (false === $chunk) {
					break;
				}

				$answer .= $chunk;
			}
		} finally {
			\fclose($stream);
		}

		if ('' === $answer) {
			throw new RuntimeException(\sprintf(
				'%s closed the connection without an answer: its service log says why.',
				$this->describe()
			));
		}

		return new ProgramAnswer($this->decode($answer));
	}

	/**
	 * Sets the stream's timeout to what is left of the call, and fails once nothing is.
	 *
	 * @param resource $stream
	 *
	 * @throws RuntimeException
	 */
	private function waitFor($stream, int $deadline): void
	{
		$left = $deadline - \hrtime(true);

		if ($left <= 0) {
			throw $this->lateFailure();
		}

		// What is left of the call, so a read that waits for all of it ends at the deadline and the
		// next turn fails above.
		\stream_set_timeout($stream, \intdiv($left, 1_000_000_000), \intdiv($left % 1_000_000_000, 1000));
	}

	/**
	 * A call past its deadline.
	 */
	private function lateFailure(): RuntimeException
	{
		return new RuntimeException(\sprintf(
			'%s did not answer within %s seconds.',
			$this->describe(),
			(string) $this->timeout
		));
	}

	/**
	 * The answer, as objects.
	 *
	 * @throws RuntimeException when it is not one JSON object
	 */
	private function decode(string $output): object
	{
		$answer = \json_decode($output, false);

		if (!\is_object($answer)) {
			throw new RuntimeException(
				\sprintf(
					'%s answered no JSON object: its answer is one object and nothing else, what it says'
						. ' goes to its standard error.',
					$this->describe()
				),
				['answered' => \mb_substr($output, 0, 400)],
			);
		}

		return $answer;
	}

	/**
	 * The program as an error names it.
	 */
	private function describe(): string
	{
		return \sprintf('The program "%s" (%s)', $this->name, \implode(' ', $this->command));
	}
}
