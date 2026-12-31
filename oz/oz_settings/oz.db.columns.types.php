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

use OZONE\Core\Columns\Types\TypeCC2;
use OZONE\Core\Columns\Types\TypeColor;
use OZONE\Core\Columns\Types\TypeDateRange;
use OZONE\Core\Columns\Types\TypeDuration;
use OZONE\Core\Columns\Types\TypeEmail;
use OZONE\Core\Columns\Types\TypeFile;
use OZONE\Core\Columns\Types\TypeGender;
use OZONE\Core\Columns\Types\TypePassword;
use OZONE\Core\Columns\Types\TypePhone;
use OZONE\Core\Columns\Types\TypeUrl;
use OZONE\Core\Columns\Types\TypeUsername;

return [
	TypePhone::NAME     => TypePhone::class,
	TypeEmail::NAME     => TypeEmail::class,
	TypeUrl::NAME       => TypeUrl::class,
	TypeUsername::NAME  => TypeUsername::class,
	TypePassword::NAME  => TypePassword::class,
	TypeCC2::NAME       => TypeCC2::class,
	TypeGender::NAME    => TypeGender::class,
	TypeFile::NAME      => TypeFile::class,
	TypeColor::NAME     => TypeColor::class,
	TypeDuration::NAME  => TypeDuration::class,
	TypeDateRange::NAME => TypeDateRange::class,
];
