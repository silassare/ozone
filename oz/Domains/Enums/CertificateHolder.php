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

namespace OZONE\Core\Domains\Enums;

/**
 * Who holds the certificate an attached domain is served with (`oz_domains.domain_cert_holder`).
 */
enum CertificateHolder: string
{
	/**
	 * The project's server, which asks it over HTTP once the domain reaches it, and renews it.
	 */
	case SERVER = 'server';

	/**
	 * A proxy or CDN in front, which shows visitors its own: the server needs one the proxy
	 * accepts for the hop to it, given by hand.
	 */
	case PROXY = 'proxy';

	/**
	 * Given by hand, a full chain and its key, with its expiry and a reminder before it.
	 */
	case HAND = 'hand';
}
