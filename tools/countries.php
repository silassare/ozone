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

// Writes oz/oz_default/oz_countries.php, the countries `oz db seed` writes (CountriesSeeder): every
// region libphonenumber numbers -- the inhabited ones, so a user of any of them can be made -- with
// its calling code and its English name, which is its `name_real` too: neither source says which
// language is a country's own.
//
// Run in development only, OZone depending on neither (`make countries`):
//   php tools/countries.php <autoload of a directory where giggsey/libphonenumber-for-php is installed>
// Needs ext-intl. The diff of the file it writes is what moved since the last run.

use libphonenumber\PhoneNumberUtil;

$autoload = $argv[1] ?? '';

if (!\is_file($autoload) || !\extension_loaded('intl')) {
	\fwrite(\STDERR, "Usage: php tools/countries.php <vendor/autoload.php with libphonenumber>, with ext-intl.\n");

	exit(1);
}

require $autoload;

$phones = PhoneNumberUtil::getInstance();
$rows   = [];

foreach ($phones->getSupportedRegions() as $cc2) {
	$name = \Locale::getDisplayRegion('-' . $cc2, 'en');

	if ('' === $name || $name === $cc2) {
		throw new RuntimeException(\sprintf('ICU has no English name for "%s".', $cc2));
	}

	$rows[$cc2] = [
		'calling_code' => '+' . $phones->getCountryCodeForRegion($cc2),
		'name'         => $name,
		'name_real'    => $name,
	];
}

\ksort($rows);

$lines = [];

foreach ($rows as $cc2 => $row) {
	$lines[] = \sprintf(
		"\t%s => [%s, %s, %s],",
		\var_export($cc2, true),
		\var_export($row['calling_code'], true),
		\var_export($row['name'], true),
		\var_export($row['name_real'], true),
	);
}

$out = \dirname(__DIR__) . '/oz/oz_default/oz_countries.php';

\file_put_contents($out, \implode("\n", [
	'<?php',
	'',
	'/**',
	' * Copyright (c) 2017-present, Emile Silas Sare',
	' *',
	' * This file is part of OZone package.',
	' *',
	' * For the full copyright and license information, please view the LICENSE',
	' * file that was distributed with this source code.',
	' */',
	'',
	'declare(strict_types=1);',
	'',
	'// Written by tools/countries.php from libphonenumber and ICU: do not edit, run it again.',
	'// cc2 => [calling code, English name, real name].',
	'',
	'return [',
	...$lines,
	'];',
	'',
]));

echo \count($rows), " countries written to {$out}\n";
