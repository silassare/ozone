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

use Gobl\DBAL\Types\Exceptions\TypesException;
use Gobl\DBAL\Types\Interfaces\TypeInterface;
use Gobl\DBAL\Types\TypeString;
use Gobl\DBAL\Types\Utils\TypeUtils;
use InvalidArgumentException;
use Override;
use OZONE\Core\Columns\Types\TypePassword;
use OZONE\Core\Crypt\Password;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\UnauthorizedException;
use OZONE\Core\Forms\Form;
use OZONE\Core\Forms\FormDataClean;
use OZONE\Core\Router\RouteInfo;

/**
 * Class CredentialsRouteGuard.
 */
final class CredentialsRouteGuard extends AbstractRouteGuard
{
	/**
	 * CredentialsRouteGuard constructor.
	 *
	 * @param array<string,string> $credentials username and password as key value pair
	 */
	public function __construct(
		private array $credentials,
		bool $is_hashed_password = false,
		private readonly ?TypeInterface $username_type = null,
		private readonly ?TypeInterface $password_type = null,
	) {
		if (empty($credentials)) {
			throw new InvalidArgumentException('Empty credentials.');
		}

		if (!$is_hashed_password) {
			foreach ($this->credentials as $user_name => $password) {
				if (!\is_string($user_name) || !\is_string($password)) {
					continue;
				}

				$this->credentials[$user_name] = Password::hash($password);
			}
		}
	}

	#[Override]
	public function toRules(): array
	{
		return [
			'credentials'   => $this->credentials,
			'username_type' => $this->username_type?->toArray(),
			'password_type' => $this->password_type?->toArray(),
		];
	}

	/**
	 * @throws TypesException
	 */
	#[Override]
	public static function fromRules(array $rules): static
	{
		$u_options = $rules['username_type'] ?? null;
		$p_options = $rules['password_type'] ?? null;

		return new self(
			$rules['credentials'],
			true,
			$u_options ? TypeUtils::getTypeInstance($u_options['type'], $u_options) : null,
			$p_options ? TypeUtils::getTypeInstance($p_options['type'], $p_options) : null,
		);
	}

	/**
	 * @return array{username:string} who was granted: the password typed is neither kept nor handed on
	 *
	 * @throws ForbiddenException
	 * @throws InvalidFormException
	 * @throws UnauthorizedException
	 */
	#[Override]
	public function check(RouteInfo $ri): array
	{
		$context = $ri->getContext();

		$username_type = $this->username_type ?? new TypeString()->oneLine();
		$password_type = $this->password_type ?? new TypePassword();
		$credentials   = $this->credentials;

		if (empty($credentials)) {
			throw new ForbiddenException(null, [
				'_reason' => 'No credentials provided.',
			]);
		}

		$form = new Form();
		$form->field($this->username_field)
			->type($username_type)
			->label('OZ_ACCESS_GRANT_FORM_USERNAME')
			->required();
		$form->field($this->password_field)
			->type($password_type)
			->label('OZ_ACCESS_GRANT_FORM_PASSWORD')
			->required();

		// What is kept, and what the route reads, is who was granted: never the password typed.
		/** @var array{username:string} $granted */
		$granted = $this->requireGrant($context, $form, function (FormDataClean $fd) use ($credentials): array {
			$req_user = (string) $fd->get($this->username_field);

			if (
				!isset($credentials[$req_user])
				|| !Password::verify($fd->get($this->password_field), $credentials[$req_user])
			) {
				throw new ForbiddenException();
			}

			return ['username' => $req_user];
		}, 'OZ_VIEW_GRANT_INVALID_CREDENTIALS');

		return $granted;
	}

	/**
	 * @return array{username:string}
	 */
	#[Override]
	public static function resolveResults(RouteInfo $ri): array
	{
		return $ri->getGuardStoredResults(self::class);
	}
}
