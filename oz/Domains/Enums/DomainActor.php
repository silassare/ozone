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
 * Who acted on an attached domain: attached it (`oz_domains.domain_attached_as`) or gave its
 * certificate by hand (`oz_domains.domain_cert_given_by`).
 *
 * The words say a relation to the domain and nothing about an identity: the owner of what the
 * domain stands for (a workspace, a store), an administrator of the project, or an operator, who
 * runs the project and may be no user of it at all.
 */
enum DomainActor: string
{
	case OWNER = 'owner';

	case ADMIN = 'admin';

	case OPERATOR = 'operator';
}
