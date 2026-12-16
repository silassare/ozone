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

namespace OZONE\Core\Auth\Identity\Enums;

/**
 * What an external identity no account holds yet does, per auth user type
 * (`OZ_IDENTITY_ACCOUNTS`).
 */
enum IdentityAccountMode: string
{
	/** It signs nobody in: it is linked from the account it belongs to, by its signed-in owner. */
	case LINK = 'link';

	/** It creates an account of the type, as a sign-up would, and is linked to it. */
	case CREATE = 'create';
}
