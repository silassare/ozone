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

namespace OZONE\Core\Router\Guards;

use Override;
use OZONE\Core\Columns\Types\TypePassword;
use OZONE\Core\Crypt\Password;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\UnauthorizedException;
use OZONE\Core\Forms\Form;
use OZONE\Core\Forms\FormDataClean;
use OZONE\Core\Router\RouteInfo;
use SensitiveParameter;

/**
 * Class PasswordProtectedRouteGuard.
 */
final class PasswordProtectedRouteGuard extends AbstractRouteGuard
{
	private string $password_hash;

	/**
	 * PasswordProtectedRouteGuard constructor.
	 *
	 * @param string $password           The password
	 * @param bool   $is_hashed_password Set to true if the password is already hashed
	 */
	public function __construct(#[SensitiveParameter] string $password, protected bool $is_hashed_password = false)
	{
		$this->password_hash = $is_hashed_password ? $password : Password::hash($password);
	}

	#[Override]
	public function toRules(): array
	{
		return [
			'password_hash' => $this->password_hash,
		];
	}

	#[Override]
	public static function fromRules(array $rules): static
	{
		return new self($rules['password_hash'], true);
	}

	/**
	 * @throws InvalidFormException
	 * @throws UnauthorizedException
	 * @throws ForbiddenException
	 */
	#[Override]
	public function check(RouteInfo $ri): bool
	{
		$context = $ri->getContext();
		$form    = new Form();
		$form->field($this->password_field)
			->type(new TypePassword())
			->label('OZ_ACCESS_GRANT_FORM_PASSWORD')
			->required();

		$this->requireGrant($context, $form, function (FormDataClean $fd): array {
			if (!Password::verify($fd->get($this->password_field), $this->password_hash)) {
				throw new ForbiddenException();
			}

			return ['granted' => true];
		}, 'OZ_VIEW_GRANT_INVALID_PASSWORD');

		return true;
	}
}
