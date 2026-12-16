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

namespace __PLH_NAMESPACE__;

use OZONE\Core\Auth\Events\AuthUserSignedUp;
use OZONE\Core\Hooks\Interfaces\BootHookReceiverInterface;

/**
 * Writes each sign-up event's values to a file, one JSON line each, for the test to read.
 */
final class SignUpEventRecorder implements BootHookReceiverInterface
{
	public static function boot(): void
	{
		AuthUserSignedUp::listen(static function (AuthUserSignedUp $event): void {
			\file_put_contents('__PLH_FILE__', \json_encode([
				'user'      => $event->user,
				'proved_by' => $event->proved_by,
			]) . "\n", \FILE_APPEND);
		});
	}
}
