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

namespace OZONE\Core\Programs;

/**
 * Class ProgramAnswer.
 *
 * What a program answered: the JSON object it wrote, and what it said on its standard error.
 */
final readonly class ProgramAnswer
{
	/**
	 * @param object       $answer the answer, decoded as objects: an empty object and an empty list
	 *                             stay two values, as they are when the answer is handed on as JSON
	 * @param list<string> $said   the lines it wrote on its standard error; a long-lived program's go
	 *                             to its supervisor's log instead, so they are empty here
	 */
	public function __construct(
		public object $answer,
		public array $said = [],
	) {}
}
