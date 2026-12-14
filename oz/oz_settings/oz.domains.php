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
	 * Whether this scope takes domains of their own attached to its host patterns
	 * (`OZONE\Core\Domains\CustomDomains`): a request to an attached domain is then served as the
	 * host its pattern builds, and `/.well-known/oz-domain` answers its token.
	 *
	 * Off by default: serving a host nobody declared is a widening a project asks for, and a scope
	 * that takes none asks nothing of the database for a host it does not know. Turn it on in the
	 * scope that serves the pattern (`scopes/{name}/settings/oz.domains.php`).
	 *
	 * @default false
	 */
	'OZ_CUSTOM_DOMAINS_ENABLED'       => false,

	/**
	 * How long, in seconds, asking a domain for its token may take, connecting included.
	 *
	 * @default 10
	 */
	'OZ_CUSTOM_DOMAINS_CHECK_TIMEOUT' => 10,

	/**
	 * The address certbot registers the certificates `oz domains certify` asks for with: Let's
	 * Encrypt writes to it about expiries and changes of its terms. Required to ask any.
	 *
	 * @default ''
	 */
	'OZ_CUSTOM_DOMAINS_TLS_EMAIL'     => '',
];
