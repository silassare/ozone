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

return [
	/**
	 * The relying party's id a passkey is made for: the host of the page asking when null (its
	 * `Origin`, where `OZ_CORS_ALLOWED_ORIGIN` lets it call the API, else the host the request
	 * reached), or a domain that host is under, so one passkey serves every subdomain of it.
	 *
	 * A passkey is bound to this id for its whole life: changing it leaves every passkey made
	 * before unusable.
	 *
	 * @default null
	 */
	'OZ_PASSKEY_RP_ID'   => null,

	/**
	 * The name an authenticator shows for the site, the host when null.
	 *
	 * @default null
	 */
	'OZ_PASSKEY_RP_NAME' => null,

	/**
	 * How long a ceremony may take, in milliseconds: the browser's timeout, and the life of its
	 * challenge.
	 *
	 * @default 300000 (5 minutes)
	 */
	'OZ_PASSKEY_TIMEOUT' => 300000,
];
