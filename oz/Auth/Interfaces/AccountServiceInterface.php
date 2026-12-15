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

namespace OZONE\Core\Auth\Interfaces;

/**
 * Interface AccountServiceInterface.
 *
 * Marks a route provider whose routes act on an account itself: signing in or out, the sessions, the
 * password, the second factor, the passkeys, the verifications, the recovery, the authorizations
 * and the rights. A request authenticated as another user ({@see ActingAsAuthenticationMethodInterface})
 * is refused on every route such a provider maps, whatever the route says: the refusal is made once,
 * where the request is authenticated, and a provider declares itself one here.
 */
interface AccountServiceInterface {}
