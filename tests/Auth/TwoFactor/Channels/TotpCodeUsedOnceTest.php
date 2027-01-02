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

namespace OZONE\Tests\Auth\TwoFactor\Channels;

use Override;
use OZONE\Core\Auth\TwoFactor\Channels\TotpChannel;
use OZONE\Core\Auth\TwoFactor\TOTP;
use OZONE\Core\Stores\StateRegistry;
use OZONE\Tests\Support\TestAuthUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A code of an authenticator app is taken once: {@see TotpChannel::useCode()}.
 *
 * @internal
 */
#[CoversClass(TotpChannel::class)]
final class TotpCodeUsedOnceTest extends TestCase
{
	#[Override]
	protected function setUp(): void
	{
		StateRegistry::store(TotpChannel::USED_CODES_NAMESPACE)->clear();
	}

	public function testACodeIsTakenOnce(): void
	{
		$user   = new TestAuthUser(id: '7');
		$secret = TOTP::generateSecret();
		$code   = TOTP::compute($secret);

		self::assertTrue(TotpChannel::useCode($user, $secret, $code));
		self::assertFalse(TotpChannel::useCode($user, $secret, $code), 'the same code again');
		self::assertTrue(TOTP::verify($secret, $code), 'it is still a valid code: having been used refused it');
	}

	public function testTheNextCodeIsTakenAfterIt(): void
	{
		$user   = new TestAuthUser(id: '7');
		$secret = TOTP::generateSecret();
		$now    = \time();

		self::assertTrue(TotpChannel::useCode($user, $secret, TOTP::compute($secret, $now)));
		self::assertTrue(TotpChannel::useCode($user, $secret, TOTP::compute($secret, $now + 30)));
	}

	public function testACodeUsedIsOneUsersWithOneSecret(): void
	{
		$secret = TOTP::generateSecret();
		$other  = TOTP::generateSecret();
		$user   = new TestAuthUser(id: '7');

		self::assertTrue(TotpChannel::useCode($user, $secret, TOTP::compute($secret)));
		self::assertTrue(TotpChannel::useCode(new TestAuthUser(id: '8'), $secret, TOTP::compute($secret)));
		self::assertTrue(TotpChannel::useCode($user, $other, TOTP::compute($other)), 'the app set up again');
	}

	public function testAWrongCodeUsesNothing(): void
	{
		$user   = new TestAuthUser(id: '7');
		$secret = TOTP::generateSecret();

		self::assertFalse(TotpChannel::useCode($user, $secret, 'wrong'));
		self::assertTrue(TotpChannel::useCode($user, $secret, TOTP::compute($secret)));
	}
}
