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

namespace OZTest\AfterCreate;

use Override;
use OZONE\Core\Plugins\AbstractPlugin;

/**
 * Class AfterCreatePlugin.
 *
 * A plugin that only adds the command its package names as its after-create step.
 */
final class AfterCreatePlugin extends AbstractPlugin
{
	public function __construct()
	{
		parent::__construct('after-create-fixture', __NAMESPACE__, __DIR__ . \DIRECTORY_SEPARATOR . '..');
	}

	#[Override]
	public static function instance(): static
	{
		return new self();
	}

	#[Override]
	public function getSettingsSource(): string
	{
		return __DIR__ . \DIRECTORY_SEPARATOR . '..' . \DIRECTORY_SEPARATOR . 'settings';
	}
}
