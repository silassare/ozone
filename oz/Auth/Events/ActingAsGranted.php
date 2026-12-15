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
 * Class ActingAsGranted.
 *
 * An authentication as a user was granted: who granted it, as whom, for which origin and until
 * when. Values only, the token never: a listener logs it.
 */
final class ActingAsGranted extends Event
{
	/**
	 * @param Context                                $context    the request that granted it
	 * @param array{auth_user_type: string, auth_user_id: string} $granted_by the selector of who granted it
	 * @param array{auth_user_type: string, auth_user_id: string} $acting_as  the selector of the user acted as
	 * @param string                                 $origin     the only origin it is accepted from
	 * @param int                                    $expire_at  when it ends, at the latest
	 * @param string                                 $ref        the authorization's reference
	 */
	public function __construct(
		public readonly Context $context,
		public readonly array $granted_by,
		public readonly array $acting_as,
		public readonly string $origin,
		public readonly int $expire_at,
		public readonly string $ref,
	) {}
}
