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

use OZONE\Core\Auth\Identity\Enums\IdentityAccountMode;
use OZONE\Core\Auth\Identity\Enums\IdentityMatching;
use OZONE\Core\Auth\Identity\UserIdentities;

/**
 * Signing in with an external identity: what an identity no account holds does, per auth user type,
 * and the flow's limits. The providers offered are in `oz.auth.identity.providers`.
 */
return [
	/**
	 * What an identity no account holds does, per auth user type, `*` for a type with no entry:
	 *
	 * - `link`: it signs nobody in; the signed-in owner of an account links it from there;
	 * - `create`: it makes an account of the type, as a sign-up would, asking what the provider did
	 *   not say; only for a type in `OZ_AUTH_USER_SIGN_UP_TYPES`, refused otherwise.
	 *
	 * @default link, for every type
	 */
	'OZ_IDENTITY_ACCOUNTS' => [
		UserIdentities::ANY_USER_TYPE => IdentityAccountMode::LINK->value,
	],

	/**
	 * What an identity no account holds does when an account of the type has its email address, per
	 * auth user type, `*` for a type with no entry:
	 *
	 * - `never`: it is refused;
	 * - `ask`: the person signs in to the account, proving it is theirs, and the identity is linked;
	 * - `verified_email`: it is linked at once when the provider verified the address; only for a type
	 *   whose sign-up proves the email address alone (`OZ_SIGNUP_VERIFICATION`), refused otherwise.
	 *
	 * @default never, for every type
	 */
	'OZ_IDENTITY_MATCHING' => [
		UserIdentities::ANY_USER_TYPE => IdentityMatching::NEVER->value,
	],

	/**
	 * How long a flow with a provider may take, from its start to its answer, and how long what it
	 * leaves to finish (an account to complete, an account to prove) is kept, in seconds.
	 *
	 * @default 600 (10 minutes)
	 */
	'OZ_IDENTITY_FLOW_LIFETIME' => 600,

	/**
	 * The time limit of a call to a provider (discovery, keys, token, user information), in seconds.
	 *
	 * @default 10
	 */
	'OZ_IDENTITY_HTTP_TIMEOUT' => 10,
];
