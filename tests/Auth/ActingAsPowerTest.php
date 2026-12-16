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

namespace OZONE\Tests\Auth;

use Override;
use OZONE\Core\Access\AccessRights;
use OZONE\Core\Access\RoleRights;
use OZONE\Core\Auth\ActingAs;
use OZONE\Core\Roles\Enums\Role;
use OZONE\Core\Roles\Roles;
use OZONE\Core\Roles\RolesUtils;
use OZONE\Tests\Support\TestAuthUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class ActingAsPowerTest.
 *
 * No user acts as someone with more power: a super admin only by a super admin, no right the one
 * acting lacks, no role they neither hold nor outweigh. The refusal of a grant, against a served
 * project, is tests/Integration/Auth/ActingAsTest.php.
 *
 * @internal
 */
#[CoversClass(ActingAs::class)]
final class ActingAsPowerTest extends TestCase
{
	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		db()->executeMulti(db()->getGenerator()->buildDatabase());

		RoleRights::set(Role::EDITOR, ['power.posts.update'], []);
		RoleRights::set(Role::ADMIN, ['power.posts.update', 'power.posts.delete'], []);
	}

	public function testASuperAdminIsActedAsBySuperAdminsOnly(): void
	{
		$super = self::user(Role::SUPER_ADMIN);

		self::assertFalse(ActingAs::mayActAs(self::user(Role::ADMIN), $super));
		self::assertSame(
			'The user is a super admin, and the one acting as them is not.',
			ActingAs::refusalOf(self::user(Role::ADMIN), $super)
		);
		self::assertFalse(ActingAs::mayActAs(self::user(), $super));
		self::assertTrue(ActingAs::mayActAs(self::user(Role::SUPER_ADMIN), $super));
	}

	public function testAUserHoldingARightTheOneActingLacksIsRefused(): void
	{
		$richer = self::user(Role::EDITOR, ['power.reports.export' => 1]);

		self::assertFalse(ActingAs::mayActAs(self::user(Role::EDITOR), $richer));
		self::assertTrue(ActingAs::mayActAs(self::user(Role::EDITOR, ['power.reports.export' => 1]), $richer));
	}

	public function testAUserHoldingARoleTheOneActingCannotHandOutIsRefused(): void
	{
		// The admin's rights given to an editor as their own: only the role tells them apart.
		$editor = self::user(Role::EDITOR, ['power.posts.delete' => 1]);

		self::assertFalse(ActingAs::mayActAs($editor, self::user(Role::ADMIN)));
	}

	public function testAnEqualOrALesserUserIsActedAs(): void
	{
		$admin = self::user(Role::ADMIN);

		self::assertTrue(ActingAs::mayActAs($admin, self::user(Role::ADMIN)), 'equal');
		self::assertTrue(ActingAs::mayActAs($admin, self::user(Role::EDITOR)), 'a lighter role, fewer rights');
		self::assertTrue(ActingAs::mayActAs($admin, self::user()), 'no role, no right');
		self::assertTrue(ActingAs::mayActAs(self::user(Role::SUPER_ADMIN), $admin));
		self::assertFalse(ActingAs::mayActAs(self::user(Role::EDITOR), $admin), 'the other way round');
	}

	/**
	 * A user with a role, or none, and rights of their own.
	 *
	 * @param array<string, int> $own
	 */
	private static function user(?Role $role = null, array $own = []): TestAuthUser
	{
		$user = new TestAuthUser('user', (string) \random_int(100_000_000, 900_000_000));

		if (null !== $role) {
			Roles::assign($user, $role);
			RolesUtils::roles($user, true);
		}

		if ([] !== $own) {
			$store = $user->getAuthUserDataStore();

			$store->setAuthUserAccessRights(new AccessRights($own, false));
			$user->setAuthUserDataStore($store);
		}

		return $user;
	}
}
