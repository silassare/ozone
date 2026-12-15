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
 * Interface ActingAsAuthenticationMethodInterface.
 *
 * An authentication as a user, granted by another one for a while: the user's own roles and rights
 * apply ({@see AuthenticationMethodInterface::isScoped()} is false), and {@see self::actingFor()}
 * says who granted it. The routes of an {@see AccountServiceInterface} refuse it.
 */
interface ActingAsAuthenticationMethodInterface extends AuthenticationMethodInterface
{
	/**
	 * The user who granted it, acting as {@see AuthenticationMethodInterface::user()}.
	 */
	public function actingFor(): AuthUserInterface;
}
