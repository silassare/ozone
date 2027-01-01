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

// Run inside a test project (`php shared_file.php`): keeps a private file and prints the path of a link
// to it that is used by the first request reading the file.

use OZONE\Core\Auth\Providers\FileAccessAuthorizationProvider;
use OZONE\Core\FS\FS;
use OZONE\Core\OZone;

require __DIR__ . '/app/boot.php';

OZone::bootstrap(require __DIR__ . '/app/app.php');

$storage = FS::getStorage(FS::PRIVATE_STORAGE);
$file    = $storage->saveRaw('shared once', 'text/plain', 'shared.txt');

$file->save();

$link = new FileAccessAuthorizationProvider(context(), $file)->generate();

echo $storage->revocableAccessUri(context(), $link)->getPath();
