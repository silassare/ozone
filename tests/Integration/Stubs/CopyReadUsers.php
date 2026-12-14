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

// Run inside a test project (`php read_users.php`): prints the users as JSON, read with the ORM, so a
// test reads what an application would whatever the engine and the column names.

use OZONE\Core\Db\OZUser;
use OZONE\Core\Db\OZUsersQuery;
use OZONE\Core\OZone;

require __DIR__ . '/app/boot.php';

OZone::bootstrap(require __DIR__ . '/app/app.php');

echo \json_encode(\array_map(static fn (OZUser $user): array => [
	'id'           => $user->getID(),
	'display_name' => $user->getDisplayName(),
	'first_name'   => $user->getFirstName(),
	'email'        => $user->getEmail(),
	'birth_date'   => (string) $user->getBirthDate(),
	'cc2'          => $user->getCc2(),
], new OZUsersQuery()->find()->fetchAllClass()), \JSON_THROW_ON_ERROR);
