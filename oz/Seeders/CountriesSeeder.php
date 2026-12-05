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

namespace OZONE\Core\Seeders;

use Override;
use OZONE\Core\Db\OZCountriesQuery;
use OZONE\Core\Db\OZCountry;
use OZONE\Core\Seeders\Interfaces\SeederInterface;

/**
 * The countries, reference data every project needs: a user names one (`cc2`), and only a country
 * of the table that is enabled is accepted, so on a project nothing seeded `oz auth-users add` could
 * make nobody. Each is written enabled; a project disables the ones it does not serve.
 *
 * Read from `oz_countries.php`, which `tools/countries.php` writes. A country already there, deleted
 * or edited, is left as it is. Written through the query builder rather than the entity, since the
 * code is the table's primary key, which an entity does not write.
 */
final class CountriesSeeder implements SeederInterface
{
	/** The data file, beside OZone's schema. */
	public const string DATA_FILE = OZ_OZONE_DIR . 'oz_default' . DS . 'oz_countries.php';

	#[Override]
	public function run(): int
	{
		/** @var array<string, array{0: string, 1: string, 2: string}> $countries */
		$countries = require self::DATA_FILE;
		$present   = [];

		foreach (OZCountriesQuery::new()->includeSoftDeletedRows()->find()->fetchAllClass() as $country) {
			$present[$country->getCc2()] = true;
		}

		$missing = [];

		foreach ($countries as $cc2 => [$calling_code, $name, $name_real]) {
			if (!isset($present[$cc2])) {
				$missing[] = [
					OZCountry::COL_CC2          => $cc2,
					OZCountry::COL_CALLING_CODE => $calling_code,
					OZCountry::COL_NAME         => $name,
					OZCountry::COL_NAME_REAL    => $name_real,
				];
			}
		}

		if ([] !== $missing) {
			OZCountriesQuery::new()->insertMulti($missing)->execute();
		}

		return \count($missing);
	}

	#[Override]
	public static function isDemo(): bool
	{
		return false;
	}
}
