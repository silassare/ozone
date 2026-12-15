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

namespace OZONE\Core\Auth\Providers;

use Override;
use OZONE\Core\App\Context;
use OZONE\Core\Auth\AuthUsers;
use OZONE\Core\Auth\Interfaces\AuthUserInterface;
use OZONE\Core\Db\OZAuth;
use OZONE\Core\Exceptions\RuntimeException;

/**
 * Class ActingAsAuthorizationProvider.
 *
 * The authorization behind an authentication as a user ({@see \OZONE\Core\Auth\ActingAs}): owned by
 * the user acted as, its payload naming who granted it, the session it was granted from and the
 * origin it is accepted from. A provider of its own, so no other method takes its token:
 * {@see \OZONE\Core\Auth\Methods\BearerAuth} and the API key accept a user's authorization only.
 */
final class ActingAsAuthorizationProvider extends AuthorizationProvider
{
	public const string NAME = 'auth:provider:acting-as';

	public const string PAYLOAD_GRANTED_BY_TYPE = 'granted_by_type';
	public const string PAYLOAD_GRANTED_BY_ID   = 'granted_by_id';
	public const string PAYLOAD_SESSION         = 'session';
	public const string PAYLOAD_ORIGIN          = 'origin';

	/**
	 * @param array<string, string> $payload
	 */
	public function __construct(Context $context, private readonly AuthUserInterface $user, private readonly array $payload = [])
	{
		parent::__construct($context);
	}

	/**
	 * The user acted as.
	 */
	public function getUser(): AuthUserInterface
	{
		return $this->user;
	}

	#[Override]
	public static function resolve(Context $context, OZAuth $auth): static
	{
		$user = AuthUsers::identifyBySelector([
			AuthUsers::FIELD_AUTH_USER_TYPE => $auth->getOwnerType(),
			AuthUsers::FIELD_AUTH_USER_ID   => $auth->getOwnerID(),
		]);

		if (!$user) {
			throw new RuntimeException('Unable to identify the user this authorization acts as.')->suspectObject($auth);
		}

		return new self($context, $user);
	}

	#[Override]
	public function getPayload(): array
	{
		return $this->payload;
	}

	#[Override]
	public static function getName(): string
	{
		return self::NAME;
	}
}
