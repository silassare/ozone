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

namespace OZONE\Core\Cli\Deploy\Events;

use OZONE\Core\Cli\Deploy\CiCheckStep;
use PHPUtils\Events\Event;

/**
 * Class CiCheckStepsCollect.
 *
 * Dispatched when `oz deploy init` writes a project's CI workflow, for a plugin to add the checks
 * of its own to it ({@see self::add()}): they run after the project's PHP tests, in the order they
 * were added. OZone adds none.
 */
final class CiCheckStepsCollect extends Event
{
	/** @var list<CiCheckStep> */
	private array $steps = [];

	/**
	 * Adds a check.
	 */
	public function add(CiCheckStep $step): static
	{
		$this->steps[] = $step;

		return $this;
	}

	/**
	 * The checks added, in order.
	 *
	 * @return list<CiCheckStep>
	 */
	public function steps(): array
	{
		return $this->steps;
	}
}
