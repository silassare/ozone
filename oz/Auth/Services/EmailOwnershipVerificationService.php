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
use OZONE\Core\Auth\Interfaces\AccountServiceInterface;
use OZONE\Core\Auth\Providers\EmailOwnershipVerificationProvider;
use OZONE\Core\Columns\Types\TypeEmail;
use OZONE\Core\Forms\Form;
use OZONE\Core\Http\Response;
use OZONE\Core\REST\ApiDoc;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;

/**
 * Class EmailOwnershipVerificationService.
 */
class EmailOwnershipVerificationService extends Service implements AccountServiceInterface
{
	public const string ROUTE_VERIFY_EMAIL = 'oz:auth:verify:email';

	#[Override]
	public static function registerRoutes(Router $router): void
	{
		$router->post('/auth/verify/email', static fn (RouteInfo $ri) => new self($ri)->init($ri))
			->name(self::ROUTE_VERIFY_EMAIL)
			->form(self::buildInitForm(...));
	}

	#[Override]
	public static function apiDoc(ApiDoc $doc): void
	{
		$tag = $doc->addTag('Authorization', 'Authorization flow endpoints.');
		$doc->addOperationFromRoute(self::ROUTE_VERIFY_EMAIL, 'POST', 'Verify Email Ownership', [
			$doc->success(['ref' => $doc->string('The authorization reference.')]),
		], [
			'tags'        => [$tag->name],
			'operationId' => 'Auth.verifyEmail',
			'description' => 'Start an email address ownership verification flow.',
		]);
	}

	private function init(RouteInfo $ri): Response
	{
		$fd    = $ri->getCleanFormData();
		$email = $fd->get('email');

		$provider = EmailOwnershipVerificationProvider::fromForm($this->getContext(), $email, $fd);

		$provider->generate();

		$this->json()
			->merge($provider->getJSONResponse());

		return $this->respond();
	}

	private static function buildInitForm(): Form
	{
		$fb = new Form();

		$fb->field('email')->type(new TypeEmail())->required(true);

		EmailOwnershipVerificationProvider::purposeFields($fb);

		return $fb;
	}
}
