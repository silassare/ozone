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

use OZONE\Core\Programs\Program;

/**
 * The programs PHP hands a request to ({@see Program}): what a server written in PHP does not do
 * itself, run by a command the project names. No request can edit this group, since it names
 * commands OZone executes.
 */
return [
	/**
	 * How a program runs unless its own entry says otherwise: `spawn` (a process per call, the
	 * request on its standard input, the answer on its standard output) or `service` (a long-lived
	 * process, reached over a Unix socket under `.ozone/run/`, which `oz deploy init` writes a unit
	 * for). Set it to `service` to run every program long-lived, and set a program's `mode` to split.
	 *
	 * @default 'spawn'
	 */
	'OZ_PROGRAMS_MODE' => 'spawn',

	/**
	 * Seconds a call is given unless its program's entry says otherwise; past it the call fails.
	 *
	 * @default 60
	 */
	'OZ_PROGRAMS_TIMEOUT' => 60,

	/**
	 * The programs, by name (a slug: lowercase letters, digits and dashes), each one:
	 *
	 * - `command`: the program and its arguments, run from the project directory;
	 * - `mode` (optional): `spawn` or `service`, else `OZ_PROGRAMS_MODE`;
	 * - `timeout` (optional): seconds, else `OZ_PROGRAMS_TIMEOUT`.
	 *
	 * A program answers one JSON object per request and nothing else on its standard output (or its
	 * connection); one that cannot answer exits non-zero (or closes the connection without an
	 * answer), and says why on its standard error. A long-lived one finds the socket to listen on in
	 * the `OZ_PROGRAM_SOCKET` environment variable, and removes a file left there before listening.
	 *
	 * @var array<string, array{command: list<string>, mode?: string, timeout?: float|int}>
	 *
	 * @default []
	 */
	'OZ_PROGRAMS' => [],
];
