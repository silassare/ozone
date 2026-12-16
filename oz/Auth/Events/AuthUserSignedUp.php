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

namespace OZONE\Core\Auth\Events;

use OZONE\Core\App\Context;
use PHPUtils\Events\Event;

/**
 * Class AuthUserSignedUp.
 *
 * A visitor made their own account: dispatched once the account is written, before they are
 * signed in to it. Not dispatched for an account made otherwise (by an administrator, a command,
 * an import), which the table's own row events see. Values only: a listener stores them or starts
 * work from them.
 */
final class AuthUserSignedUp extends Event
{
	/**
	 * Prefix of {@see self::$proved_by} for an account made from an external identity, followed by
	 * the provider's name.
	 */
	public const string PROVED_BY_IDENTITY = 'identity:';

	/**
	 * @param Context                                             $context   the request that made it
	 * @param array{auth_user_type: string, auth_user_id: string} $user      the selector of the new user
	 * @param null|string                                         $proved_by what proved the identifier
	 *                                                                       they signed up with: the name
	 *                                                                       of the verification provider
	 *                                                                       (`auth:provider:email:verify`
	 *                                                                       ...), `identity:<provider>`
	 *                                                                       for an external identity
	 *                                                                       whose email address it
	 *                                                                       verified, null when nothing
	 */
	public function __construct(
		public readonly Context $context,
		public readonly array $user,
		public readonly ?string $proved_by,
	) {}
}
