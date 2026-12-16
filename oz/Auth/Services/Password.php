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

namespace OZONE\Core\Auth\Services;

use Override;
use OZONE\Core\App\Service;
use OZONE\Core\Auth\AuthUsers;
use OZONE\Core\Auth\Interfaces\AccountServiceInterface;
use OZONE\Core\Columns\Types\TypePassword;
use OZONE\Core\Exceptions\BadRequestException;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\UnauthorizedException;
use OZONE\Core\Forms\Form;
use OZONE\Core\REST\ApiDoc;
use OZONE\Core\Roles\RolesUtils;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;
use Throwable;

/**
 * Class Password.
 */
final class Password extends Service implements AccountServiceInterface
{
	public const string ROUTE_PASS_EDIT_BY_AS_ADMIN = 'oz:pass-edit-as-admin';
	public const string ROUTE_PASS_EDIT_AS_SELF     = 'oz:pass-edit-as-self';

	protected const string FIELD_PASS_NEW     = 'pass_new';
	protected const string FIELD_PASS_CURRENT = 'pass_current';

	/**
	 * Edit password: verified user only.
	 *
	 * The current password is asked of an auth user who has one; one who has none sets their first.
	 *
	 * @throws UnauthorizedException
	 * @throws InvalidFormException
	 */
	public function actionEditOwnPass(RouteInfo $ri): void
	{
		$context = $ri->getContext();
		$user    = $context->auth()->user();
		$current = $ri->getCleanFormField(self::FIELD_PASS_CURRENT);
		$current = \is_string($current) && '' !== $current ? $current : null;

		if (null !== $user->getAuthPassword() && null === $current) {
			throw new InvalidFormException(null, ['field' => self::FIELD_PASS_CURRENT]);
		}

		AuthUsers::updatePassword(
			$user,
			$ri->getCleanFormField(self::FIELD_PASS_NEW),
			$current
		);

		$this->json()
			->setDone('OZ_PASSWORD_EDIT_SUCCESS');
	}

	/**
	 * Edit password: admin only.
	 *
	 * @throws BadRequestException
	 * @throws UnauthorizedException
	 */
	public function actionEditPassByAdmin(RouteInfo $ri): void
	{
		$user = AuthUsers::identifyBySelector($ri->getCleanFormData());

		if (!$user) {
			throw new BadRequestException();
		}

		AuthUsers::updatePassword($user, $ri->getCleanFormField(self::FIELD_PASS_NEW));

		$this->json()
			->setDone('OZ_PASSWORD_EDIT_SUCCESS');
	}

	/**
	 * @throws Throwable
	 */
	#[Override]
	public static function registerRoutes(Router $router): void
	{
		$router
			->group('/password/edit', static function (Router $router): void {
				$router
					->map(['PATCH', 'POST'], '/admin', static function (RouteInfo $ri) {
						$s = new self($ri);
						$s->actionEditPassByAdmin($ri);

						return $s->respond();
					})
					->name(self::ROUTE_PASS_EDIT_BY_AS_ADMIN)
					->form(AuthUsers::selectorForm(...))
					->withRole(RolesUtils::admin());

				$router
					->map(['PATCH', 'POST'], '/self', static function (RouteInfo $ri) {
						$s = new self($ri);
						$s->actionEditOwnPass($ri);

						return $s->respond();
					})
					->name(self::ROUTE_PASS_EDIT_AS_SELF)
					->form(self::currentPassForm(...));
			})
			->form(self::newPassForm(...));
	}

	public static function newPassForm(): Form
	{
		$form = new Form();
		$form
			->field(self::FIELD_PASS_NEW)
			->type(new TypePassword())
			->required()
			->doubleCheck();

		return $form;
	}

	/**
	 * The current password: not required by the form, since an auth user with no password has none
	 * to give; {@see self::actionEditOwnPass()} asks it of one who has.
	 */
	public static function currentPassForm(): Form
	{
		$form = new Form();
		$form->field(self::FIELD_PASS_CURRENT);

		return $form;
	}

	#[Override]
	public static function apiDoc(ApiDoc $doc): void
	{
		$tag = $doc->addTag('Auth', 'Authentication endpoints.');

		$doc->addOperationFromRoute(
			self::ROUTE_PASS_EDIT_BY_AS_ADMIN,
			'POST',
			'Edit Password (Admin)',
			[
				$doc->success([]),
			],
			[
				'tags'        => [$tag->name],
				'operationId' => 'Auth.editPasswordAsAdmin',
				'description' => 'Change a user password (admin only).',
			]
		);

		$doc->addOperationFromRoute(
			self::ROUTE_PASS_EDIT_AS_SELF,
			'POST',
			'Edit Password (Self)',
			[
				$doc->success([]),
			],
			[
				'tags'        => [$tag->name],
				'operationId' => 'Auth.editPasswordAsSelf',
				'description' => 'Change the current user own password.',
			]
		);
	}
}
