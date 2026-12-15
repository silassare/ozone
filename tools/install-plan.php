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

// Writes again, in the `install` script, the section that installs PHP and Node: the provisioner's
// plans (OZONE\Core\Cli\Server\InstallScriptPlan), so the script installs them the way a provision
// does. Run after a change to the provisioner's PHP or Node steps, or to composer.json's PHP
// requirements (`make install-plan`); tests/Cli/Server/InstallScriptPlanTest.php fails until it is.

use OZONE\Core\Cli\Server\InstallScriptPlan;

require __DIR__ . '/../vendor/autoload.php';

$path = __DIR__ . '/../install';

\file_put_contents($path, InstallScriptPlan::apply((string) \file_get_contents($path)));
