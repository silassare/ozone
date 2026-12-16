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

use OZONE\Core\Http\Client\AddressGuard;
use OZONE\Core\Http\Client\HttpClient;

/**
 * The calls the server makes to other servers ({@see HttpClient}): their
 * limits, and the private addresses they may reach.
 */
return [
	/**
	 * The time limit of one exchange, in seconds.
	 *
	 * @default 10
	 */
	'OZ_HTTP_CLIENT_TIMEOUT' => 10,

	/**
	 * The largest answer read, in bytes; a larger one fails the call.
	 *
	 * @default 10485760 (10 MiB)
	 */
	'OZ_HTTP_CLIENT_MAX_BODY' => 10485760,

	/**
	 * Host names (`minio`, `localhost`) and IP addresses or ranges (`10.0.0.0/8`, `fd00::/8`) a call
	 * may reach though they are loopback, private, link-local or another address that leads back into
	 * the machine or its network, refused otherwise
	 * ({@see AddressGuard::REFUSED_RANGES}). A name is the host of the
	 * address called, without its port. A host allowed here may also be called over plain http where
	 * a caller asks for https only (a provider run on this machine for development).
	 *
	 * @default [] (none)
	 */
	'OZ_HTTP_CLIENT_ALLOWED_PRIVATE' => [],
];
