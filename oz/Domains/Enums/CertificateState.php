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
 * Where the certificate of an attached domain stands (`oz_domains.domain_cert_state`).
 */
enum CertificateState: string
{
	/**
	 * Nothing is asked for a domain that does not reach the project.
	 */
	case WAITING = 'waiting';

	/**
	 * To be issued by the server, or installed from what was given by hand.
	 */
	case PENDING = 'pending';

	/**
	 * In place, until `domain_cert_valid_to`.
	 */
	case VALID = 'valid';

	/**
	 * Not issued: why is kept beside it, and nothing is asked again until somebody asks.
	 */
	case FAILED = 'failed';
}
