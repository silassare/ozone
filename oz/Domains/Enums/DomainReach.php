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
 * Whether an attached domain leads to the project (`oz_domains.domain_reach`), as the domain itself
 * answers: never as its DNS says, since a proxy in front shows its own addresses.
 */
enum DomainReach: string
{
	/**
	 * Not asked yet, or not answered yet: a domain just attached.
	 */
	case CHECKING = 'checking';

	/**
	 * The domain answered with the token this project serves for it.
	 */
	case REACHES = 'reaches';

	/**
	 * The domain answered otherwise, or not at all: why is kept beside it.
	 */
	case UNREACHABLE = 'unreachable';
}
