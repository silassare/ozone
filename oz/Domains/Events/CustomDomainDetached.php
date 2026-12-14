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

namespace OZONE\Core\Domains\Events;

use OZONE\Core\Domains\CustomDomains;
use PHPUtils\Events\Event;

/**
 * Class CustomDomainDetached.
 *
 * Fired once a domain is detached: it answers no more, and the owner of what it stood for may be told.
 *
 * It carries the domain as the API answers it ({@see CustomDomains::toArray()}): values, never the
 * certificate given by hand.
 */
final class CustomDomainDetached extends Event
{
	/**
	 * @param array<string, mixed> $domain
	 */
	public function __construct(public readonly array $domain) {}
}
