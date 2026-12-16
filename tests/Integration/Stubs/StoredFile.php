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

// Run inside a test project (`php stored_file.php <put|drop|read> [id]`): a file kept by the private
// storage, mapped to an S3 service, written, its object removed, or read, through the storage as an
// application would.

use OZONE\Core\FS\Drivers\MinioStorage;
use OZONE\Core\FS\FS;
use OZONE\Core\OZone;

require __DIR__ . '/app/boot.php';

OZone::bootstrap(require __DIR__ . '/app/app.php');

$storage = FS::getStorage(FS::PRIVATE_STORAGE);

if (!$storage instanceof MinioStorage) {
	\fwrite(\STDERR, 'The private storage is not on S3.');

	exit(1);
}

$action = $argv[1] ?? '';

if ('put' === $action) {
	MinioStorage::client()->createBucket($storage->getBucket());

	$file = $storage->saveRaw('kept on s3', 'text/plain', 'copied.txt');

	$file->save();

	echo $file->getID();

	exit(0);
}

$file = FS::getFileByID((string) ($argv[2] ?? ''));

if (null === $file) {
	\fwrite(\STDERR, 'No such file.');

	exit(1);
}

if ('drop' === $action) {
	$storage->delete($file);

	exit(0);
}

echo $storage->exists($file) ? (string) $storage->getStream($file) : 'missing';
