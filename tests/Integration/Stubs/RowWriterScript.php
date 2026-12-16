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

// Run inside a test project (`php row_writer.php`), with no request: writes an account and its
// transactions through `RowWriter`, as a job would, then tries a relation that is not writable, and
// prints what came of both as JSON.

use OZONE\Core\CRUD\RowWriter;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\OZone;

require __DIR__ . '/app/boot.php';

OZone::bootstrap(require __DIR__ . '/app/app.php');

$writer  = new RowWriter(db()->getTableOrFail('accounts'));
$account = $writer->create([
	'label'        => 'written by a job',
	'transactions' => [['state' => 'first'], ['state' => 'second']],
]);
$id      = (string) ($account->toArray()['account_id'] ?? '');
$updated = $writer->update($account->toIdentityFilters(), ['label' => 'updated by a job']);

$refused = null;

try {
	$writer->create([
		'label'               => 'never written',
		'listed_transactions' => [['state' => 'refused']],
	]);
} catch (InvalidFormException $e) {
	$refused = $e->getMessage();
}

echo \json_encode([
	'id'      => $id,
	'label'   => $updated->toArray()['account_label'] ?? null,
	'refused' => $refused,
], \JSON_THROW_ON_ERROR);
