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

use OZONE\Core\Seeders\CountriesSeeder;

// The seeders `oz db seed` runs (`OZONE\Core\Seeders\Interfaces\SeederInterface`), class => enabled:
// OZone's own, then a project's and its plugins', each declared in the settings it ships.
return [
	CountriesSeeder::class => true,
];
