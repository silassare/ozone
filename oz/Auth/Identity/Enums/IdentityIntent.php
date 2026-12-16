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
 * What a flow with an identity provider was started for.
 */
enum IdentityIntent: string
{
	/** Signing in, or up where the type creates accounts. */
	case SIGN_IN = 'sign-in';

	/** Linking the identity to the signed-in user's account. */
	case LINK = 'link';
}
