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
 * Class CustomDomainCertificateExpiring.
 *
 * Fired once per certificate given by hand, when it is as close to its expiry as its reminder says
 * (`domain_cert_remind_days`): who is reminded is `$domain['cert']['remind_who']`, and sending the
 * reminder is the listener's, since who the owner and the operators are is the project's to know.
 *
 * It carries the domain as the API answers it ({@see CustomDomains::toArray()}).
 */
final class CustomDomainCertificateExpiring extends Event
{
	/**
	 * @param array<string, mixed> $domain
	 */
	public function __construct(public readonly array $domain) {}
}
