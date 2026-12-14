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
 * Who is reminded that a certificate given by hand expires (`oz_domains.domain_cert_remind_who`).
 */
enum ReminderRecipients: string
{
	case ALL = 'all';

	case OPERATORS = 'operators';

	case OWNER = 'owner';
}
