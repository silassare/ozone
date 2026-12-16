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

use OZONE\Core\Access\Services\AccessRightsService;
use OZONE\Core\Auth\Services\AccountRecovery;
use OZONE\Core\Auth\Services\AuthorizationService;
use OZONE\Core\Auth\Services\EmailOwnershipVerificationService;
use OZONE\Core\Auth\Services\IdentitySignIn;
use OZONE\Core\Auth\Services\Login;
use OZONE\Core\Auth\Services\Logout;
use OZONE\Core\Auth\Services\Passkeys;
use OZONE\Core\Auth\Services\Password;
use OZONE\Core\Auth\Services\Sessions;
use OZONE\Core\Auth\Services\TwoFactorSetup;
use OZONE\Core\Auth\Services\PhoneOwnershipVerificationService;
use OZONE\Core\Auth\Services\SignUp;
use OZONE\Core\Auth\Services\TNet;
use OZONE\Core\Domains\Services\CustomDomainsService;
use OZONE\Core\Forms\Resume\Services\ResumableFormService;
use OZONE\Core\FS\Services\UploadFiles;
use OZONE\Core\REST\Services\ApiDocService;
use OZONE\Core\Services\CaptchaCode;
use OZONE\Core\Services\LinkTo;
use OZONE\Core\Services\QRCode;

return [
	UploadFiles::class                       => true,
	CaptchaCode::class                       => true,
	QRCode::class                            => true,
	LinkTo::class                            => true,
	TNet::class                              => true,
	SignUp::class                            => true,
	Login::class                             => true,
	Logout::class                            => true,
	Password::class                          => true,
	TwoFactorSetup::class                    => true,
	Sessions::class                          => true,
	Passkeys::class                          => true,
	IdentitySignIn::class                    => true,
	AccountRecovery::class                   => true,
	AuthorizationService::class              => true,
	PhoneOwnershipVerificationService::class => true,
	EmailOwnershipVerificationService::class => true,
	ApiDocService::class                     => true,
	AccessRightsService::class               => true,
	ResumableFormService::class              => true,
	CustomDomainsService::class              => true,
];
