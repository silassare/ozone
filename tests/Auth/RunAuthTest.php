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
use OZONE\Core\Access\RoleRights;
use OZONE\Core\App\Context;
use OZONE\Core\App\ContextAuth;
use OZONE\Core\Auth\Methods\RunAuth;
use OZONE\Core\Auth\RunAuthUser;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Http\HTTPEnvironment;
use OZONE\Core\Roles\Enums\Role;
use OZONE\Core\Roles\Roles;
use OZONE\Core\Roles\RolesUtils;
use OZONE\Core\Router\RouteInfo;
use OZONE\Tests\Support\TestAuthUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Class RunAuthTest.
 *
 * A run is who an automation or a job is, with no request: in force for what it calls and put
 * back after, capped by the rights it was declared with, signing in as no one with more power,
 * nested to a bound, and kept as a payload that is checked again.
 *
 * @internal
 */
#[CoversClass(RunAuth::class)]
#[CoversClass(RunAuthUser::class)]
#[CoversClass(ContextAuth::class)]
final class RunAuthTest extends TestCase
{
	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		db()->executeMulti(db()->getGenerator()->buildDatabase());

		RoleRights::set(Role::EDITOR, ['run.posts.update', 'run.posts.delete'], []);
	}

	public function testARunAsNoOneHoldsExactlyItsRightsAndIsPutBackAfter(): void
	{
		$context = self::context();
		$before  = $context->authState()->current();
		$run     = RunAuth::of(new RunAuthUser('nightly-digest', ['run.posts.read']), ['run.posts.read'], 'nightly-digest');

		$seen = $context->runAs($run, static function () use ($context): array {
			$auth = $context->auth();

			return [
				$auth->isScoped(),
				$auth->user()->getAuthUserType(),
				$auth->getAccessRights()->can('run.posts.read'),
				$auth->getAccessRights()->can('run.posts.delete'),
			];
		});

		self::assertSame([true, RunAuthUser::TYPE, true, false], $seen);
		self::assertSame($before, $context->authState()->current());
	}

	public function testARunAsAPersonIsCappedByItsDeclaredRights(): void
	{
		$editor = self::user(Role::EDITOR);
		$rights = RunAuth::of($editor, ['run.posts.update'], 'tidy-posts')->getAccessRights();

		self::assertTrue($rights->can('run.posts.update'));
		// Their role allows it; the run was not declared with it.
		self::assertFalse($rights->can('run.posts.delete'));
		// Declared, but not theirs: a run gives nothing the person lacks.
		self::assertFalse(RunAuth::of($editor, ['run.reports.export'], 'export')->getAccessRights()->can('run.reports.export'));
	}

	public function testWhatWasInForceIsPutBackWhenTheRunThrows(): void
	{
		$context = self::context();
		$before  = $context->authState()->current();

		try {
			$context->runAs(RunAuth::of(new RunAuthUser('failing', []), [], 'failing'), static function (): never {
				throw new RuntimeException('failed');
			});
		} catch (RuntimeException) {
		}

		self::assertSame($before, $context->authState()->current());
	}

	public function testRunsNestToABound(): void
	{
		$state = self::context()->authState();
		$run   = RunAuth::of(new RunAuthUser('loop', []), [], 'loop');

		for ($i = 0; $i < ContextAuth::RUN_DEPTH_MAX; ++$i) {
			$state->runAs($run);
		}

		try {
			$state->runAs($run);
			self::fail('A run nested past the bound was put in force.');
		} catch (RuntimeException $e) {
			self::assertStringContainsString('nested too deep', $e->getMessage());
		}
	}

	public function testARunSignsInAsNoOneWithMorePower(): void
	{
		$run = RunAuth::of(self::user(Role::EDITOR), ['run.posts.update'], 'moderate');

		try {
			$run->signIn(self::user(Role::SUPER_ADMIN));
			self::fail('A run signed in as a super admin.');
		} catch (ForbiddenException $e) {
			self::assertSame('OZ_AUTH_ACTING_AS_MORE_POWER', $e->getMessage());
		}

		$lesser = self::user();
		$signed = $run->signIn($lesser);

		self::assertSame($lesser, $signed->user());
		self::assertSame(['run.posts.update'], $signed->rights());
	}

	public function testItsPayloadIsCheckedAgain(): void
	{
		$run  = RunAuth::of(new RunAuthUser('weekly', ['run.posts.read']), ['run.posts.read'], 'weekly');
		$back = RunAuth::fromPayload($run->toPayload());

		self::assertSame(['user' => null, 'rights' => ['run.posts.read'], 'label' => 'weekly'], $run->toPayload());
		self::assertSame('weekly', $back->user()->getAuthIdentifier());
		self::assertTrue($back->getAccessRights()->can('run.posts.read'));

		$this->expectException(ForbiddenException::class);

		// A user who is not stored: gone by the time the run starts.
		RunAuth::fromPayload(['user' => ['auth_user_type' => 'user', 'auth_user_id' => '1'], 'rights' => [], 'label' => 'gone']);
	}

	public function testItIsNeverReadFromARequest(): void
	{
		$route = new ReflectionClass(RouteInfo::class)->newInstanceWithoutConstructor();

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('never read from a request');

		RunAuth::get($route, 'realm');
	}

	private static function context(): Context
	{
		return new Context(HTTPEnvironment::mock([]), null, Context::root());
	}

	private static function user(?Role $role = null): TestAuthUser
	{
		$user = new TestAuthUser('user', (string) \random_int(100_000_000, 900_000_000));

		if (null !== $role) {
			Roles::assign($user, $role);
			RolesUtils::roles($user, true);
		}

		return $user;
	}
}
