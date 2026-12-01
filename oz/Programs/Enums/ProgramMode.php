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

namespace OZONE\Core\Programs\Enums;

/**
 * Enum ProgramMode.
 *
 * How a program runs: a process per call, or one long-lived process reached over a socket.
 */
enum ProgramMode: string
{
	/**
	 * A process per call: the request on its standard input, the answer on its standard output.
	 */
	case SPAWN = 'spawn';

	/**
	 * A long-lived process, supervised apart, reached over a Unix socket: one request per
	 * connection, then one answer.
	 */
	case SERVICE = 'service';
}
