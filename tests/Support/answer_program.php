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

/*
 * A program speaking OZone's program protocol, run as its own process by {@see ProgramTest}:
 * spawned, or long-lived on the socket named by `OZ_PROGRAM_SOCKET`. One handler serves both, as a
 * real program's code does. What it does is what the request's `do` says: `echo` answers the
 * request, `fail` answers nothing (said on stderr), `garbage` answers what is not JSON, `sleep`
 * answers after `seconds`.
 */

/**
 * The answer to a request, or null for none.
 */
function answer(string $request): ?string
{
	$asked = \json_decode($request, true);
	$do    = \is_array($asked) ? ($asked['do'] ?? 'echo') : 'echo';

	if ('fail' === $do) {
		\fwrite(\STDERR, "refused on purpose\n");

		return null;
	}

	if ('garbage' === $do) {
		return 'not json';
	}

	if ('sleep' === $do) {
		\usleep((int) (1e6 * (float) ($asked['seconds'] ?? 1)));
	}

	return (string) \json_encode(['echoed' => $asked, 'empty' => new stdClass(), 'pid' => \getmypid()]);
}

$socket = \getenv('OZ_PROGRAM_SOCKET');

if (false === $socket || '' === $socket) {
	$answer = answer((string) \stream_get_contents(\STDIN));

	if (null === $answer) {
		exit(3);
	}

	echo $answer;

	exit(0);
}

if (\file_exists($socket)) {
	\unlink($socket);
}

$server = \stream_socket_server('unix://' . $socket, $errno, $errstr);

if (false === $server) {
	\fwrite(\STDERR, $errstr . "\n");

	exit(1);
}

while ($connection = @\stream_socket_accept($server, -1)) {
	$answer = answer((string) \stream_get_contents($connection));

	if (null !== $answer) {
		\fwrite($connection, $answer);
	}

	\fclose($connection);
}
