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

use Closure;
use OZONE\Core\Cli\Process;
use OZONE\Core\Exceptions\RuntimeException;

/**
 * A port of this machine's loopback forwarded over SSH, open until {@see self::close()} or until the
 * object goes away ({@see SshHost::tunnel()}).
 *
 * Open means answering: the tunnel is handed over once its local port accepts a connection, so what
 * connects through it next does not race the client setting it up. A forward the server refuses ends
 * the client at once (`ExitOnForwardFailure`), and is reported with what the client said.
 */
final class SshTunnel
{
	/** Seconds a tunnel may take to answer before it is given up. */
	public const float OPEN_TIMEOUT = 20.0;

	private function __construct(private readonly Process $process, public readonly int $port) {}

	public function __destruct()
	{
		$this->close();
	}

	/**
	 * Starts the client and waits for its local port to answer.
	 *
	 * @param Closure(int):list<string> $command the client's command line for a local port
	 * @param string                    $host    the host, as an error names it
	 */
	public static function open(Closure $command, string $host): self
	{
		$port    = self::freePort();
		$process = new Process($command($port), null, null, null, null);

		$process->start();

		$deadline = \microtime(true) + self::OPEN_TIMEOUT;

		while (\microtime(true) < $deadline) {
			if (!$process->isRunning()) {
				throw new RuntimeException(\sprintf(
					'The SSH tunnel to %s closed as it opened: %s',
					$host,
					\trim($process->getErrorOutput()) ?: 'the client said nothing.'
				));
			}

			$socket = @\fsockopen('127.0.0.1', $port, $errno, $error, 0.5);

			if (false !== $socket) {
				\fclose($socket);

				return new self($process, $port);
			}

			\usleep(100_000);
		}

		$process->stop(0);

		throw new RuntimeException(\sprintf(
			'The SSH tunnel to %s did not answer within %d seconds.',
			$host,
			(int) self::OPEN_TIMEOUT
		));
	}

	/**
	 * Whether the tunnel still forwards.
	 */
	public function isOpen(): bool
	{
		return $this->process->isRunning();
	}

	/**
	 * Why the server refused to forward a connection made through the tunnel, as the client said
	 * it, or null where it refused none so far.
	 *
	 * A server may refuse every forward (`AllowTcpForwarding no`, Alpine's default) while the
	 * tunnel itself opens: the refusal comes with each connection, which then reads nothing.
	 */
	public function refusal(): ?string
	{
		foreach (\explode("\n", $this->process->getErrorOutput()) as $line) {
			if (\str_contains($line, 'open failed')) {
				return \trim($line);
			}
		}

		return null;
	}

	/**
	 * Ends the client, and with it the forward.
	 */
	public function close(): void
	{
		if ($this->process->isRunning()) {
			$this->process->stop(2);
		}
	}

	/**
	 * A port of the loopback no one listens on now: the system's pick for port 0, let go again.
	 */
	private static function freePort(): int
	{
		$server = \stream_socket_server('tcp://127.0.0.1:0', $errno, $error);

		if (false === $server) {
			throw new RuntimeException(\sprintf('No free local port for an SSH tunnel: %s', $error));
		}

		$name = (string) \stream_socket_get_name($server, false);

		\fclose($server);

		return (int) \substr($name, (int) \strrpos($name, ':') + 1);
	}
}
