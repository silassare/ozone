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

namespace OZONE\Core\FS;

use Gobl\Exceptions\GoblException;
use OZONE\Core\Auth\Enums\AuthorizationSecretType;
use OZONE\Core\Auth\Providers\FileAccessAuthorizationProvider;
use OZONE\Core\Db\OZFile;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\NotFoundException;
use OZONE\Core\Exceptions\UnauthorizedException;
use OZONE\Core\Router\RouteInfo;

/**
 * Class FileAccess.
 */
class FileAccess
{
	/**
	 * Checks if the given file can be accessed.
	 *
	 * If the file has guards rules, they will be checked.
	 *
	 * An authorization is used by the request that reads the file: a HEAD request, which reads
	 * nothing, has its secret checked and leaves the authorization to the GET that follows.
	 *
	 * @throws InvalidFormException
	 * @throws NotFoundException
	 * @throws UnauthorizedException
	 * @throws GoblException
	 */
	public static function check(OZFile $file, RouteInfo $ri, string $auth_key, ?string $auth_ref = null): void
	{
		$expected = $file->getKey();

		// if no auth ref, we check the file key as this is a direct access
		if (!$auth_ref) {
			if (!\hash_equals($expected, $auth_key)) {
				throw new NotFoundException(null, [
					'_reason' => 'Invalid file key.',
				]);
			}
		} else {
			$context = $ri->getContext();
			$auth    = new FileAccessAuthorizationProvider($context, $file);
			$auth->getCredentials()
				->setReference($auth_ref)
				->setToken($auth_key);

			if ($context->getRequest()->isHead()) {
				$auth->verify(AuthorizationSecretType::TOKEN);
			} else {
				$auth->authorize(AuthorizationSecretType::TOKEN);
			}
		}

		$guards = $file->getAccessGuards();

		if (!empty($guards)) {
			foreach ($guards as $guard) {
				$guard->check($ri);
			}
		}
	}
}
