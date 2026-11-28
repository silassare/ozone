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

use Gobl\DBAL\Types\TypeString;
use Override;
use OZONE\Core\App\Context;
use OZONE\Core\App\JSONResponse;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\UnauthorizedException;
use OZONE\Core\Forms\Form;
use OZONE\Core\Forms\FormDataClean;
use OZONE\Core\Router\Interfaces\RouteGuardInterface;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Views\AccessGrantView;
use OZONE\Core\Utils\Hasher;

/**
 * Class AbstractRouteGuard.
 */
abstract class AbstractRouteGuard implements RouteGuardInterface
{
	protected string $username_field = 'user';
	protected string $password_field = 'password';

	#[Override]
	public static function resolveResults(RouteInfo $ri): mixed
	{
		return $ri->getGuardStoredResults(static::class);
	}

	/**
	 * Asks for a form, checks what was submitted with `$grant`, and keeps **what it granted**: never
	 * the form, which holds the secret that was typed.
	 *
	 * `$grant` answers what the route may read of the grant (`resolveResults()`), or throws
	 * `ForbiddenException` when it grants nothing; the form is then shown again with `$refused` (a
	 * lang key) above it, as a page that says what was wrong and lets the visitor try again, and
	 * nothing is kept. A submission the form itself refuses is shown again the same way, with the
	 * form's own message. What a grant answered is kept in the auth store for this address, so a later
	 * visit is granted without the form.
	 *
	 * @param callable(FormDataClean): array<string, mixed> $grant
	 *
	 * @return array<string, mixed> what `$grant` answered, now or on an earlier visit
	 *
	 * @throws UnauthorizedException
	 * @throws InvalidFormException
	 */
	protected function requireGrant(Context $context, Form $form, callable $grant, string $refused): array
	{
		$request   = $context->getRequest();
		$state     = $context->requireAuthStore();
		$uri       = $request->getUri();
		$reference = Hasher::hash32((string) $uri);
		$key       = \sprintf('route_guard.grants.%s', $reference);
		$kept      = $state->get($key);

		if (\is_array($kept)) {
			return $kept;
		}

		$error = null;

		if ($reference === $request->getUnsafeFormField('grant_form_ref')) {
			try {
				$granted = $grant($form->validate($request->getUnsafeFormData()));
				$state->set($key, $granted);

				return $granted;
			} catch (InvalidFormException $e) {
				// A field the form refuses (too short, missing): said above the form, as a refusal is.
				$error = $e->getMessage();
			} catch (ForbiddenException) {
				$error = $refused;
			}
		}

		$form->submitTo($uri);
		$form->field('grant_form_ref')
			->type(new TypeString()->default($reference))
			->hidden()
			->required();

		$exception = new UnauthorizedException($error);

		if ($context->shouldReturnJSON()) {
			$json = new JSONResponse();

			$json->setError($exception->getMessage())
				->setForm($form);

			$response = $context->getResponse()
				->withJson($json->toEnvelope($context));
		} else {
			$response = new AccessGrantView($context)->renderAccessGrantForm($form, $error);
		}

		throw $exception->setCustomResponse($response);
	}
}
