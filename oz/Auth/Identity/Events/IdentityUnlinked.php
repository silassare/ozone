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

namespace OZONE\Core\Auth\Identity\Events;

use OZONE\Core\App\Context;
use OZONE\Core\Auth\Interfaces\AuthUserInterface;
use PHPUtils\Events\Event;

/**
 * An external identity was unlinked from an auth user's account.
 */
final class IdentityUnlinked extends Event
{
	/**
	 * @param string $provider the provider, as the project names it
	 * @param string $subject  who the user is at the provider
	 */
	public function __construct(
		public readonly Context $context,
		public readonly AuthUserInterface $user,
		public readonly string $provider,
		public readonly string $subject,
	) {}
}
