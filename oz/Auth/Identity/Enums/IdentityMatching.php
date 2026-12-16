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
 * What an external identity no account holds yet does when an account of the type already has its
 * email address, per auth user type (`OZ_IDENTITY_MATCHING`).
 */
enum IdentityMatching: string
{
	/** Nothing: the identity is refused, the address being taken. */
	case NEVER = 'never';

	/**
	 * The person is asked to prove the account is theirs, by signing in to it, and the identity is
	 * then linked to it.
	 */
	case ASK = 'ask';

	/**
	 * The identity is linked to the account at once, when the provider says it verified the address:
	 * allowed only for a type whose sign-up proves the email address, so the account's address was
	 * proven too.
	 */
	case VERIFIED_EMAIL = 'verified_email';
}
