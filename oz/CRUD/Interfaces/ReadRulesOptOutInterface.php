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

namespace OZONE\Core\CRUD\Interfaces;

/**
 * Interface ReadRulesOptOutInterface.
 *
 * A collection of a table is served under its table's read rules, its row scope included: what a
 * collection answers is rows of the table, and a collection that left them out would serve rows
 * the reader may not read. One that must answer otherwise -- a public listing of rows the rules
 * keep to their owners, a count everybody sees -- says so by implementing this, with its reason.
 */
interface ReadRulesOptOutInterface
{
	/**
	 * Why this collection is served without its table's read rules: never empty.
	 */
	public function readRulesOptOutReason(): string;
}
