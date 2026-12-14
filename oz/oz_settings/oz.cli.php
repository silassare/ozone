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

use OZONE\Core\Auth\Cli\AuthUsersCmd;
use OZONE\Core\Cli\Cmd\CronCmd;
use OZONE\Core\Cli\Cmd\DbCmd;
use OZONE\Core\Cli\Cmd\DeployCmd;
use OZONE\Core\Cli\Cmd\DoctorCmd;
use OZONE\Core\Cli\Cmd\LangCmd;
use OZONE\Core\Cli\Cmd\PluginsCmd;
use OZONE\Core\Cli\Cmd\ProjectCmd;
use OZONE\Core\Cli\Cmd\RevisionsCmd;
use OZONE\Core\Cli\Cmd\RoutesCmd;
use OZONE\Core\Cli\Cmd\ScopesCmd;
use OZONE\Core\Cli\Cmd\ServerCmd;
use OZONE\Core\Cli\Cmd\ServicesCmd;
use OZONE\Core\Cli\Cmd\SettingsCmd;
use OZONE\Core\Domains\Cli\DomainsCmd;
use OZONE\Core\Maintenance\Cli\MaintenanceCmd;
use OZONE\Core\Migrations\Cli\MigrationsCmd;
use OZONE\Core\Queue\Cli\JobsCmd;

return [
	'project'     => ProjectCmd::class,
	'scopes'      => ScopesCmd::class,
	'db'          => DbCmd::class,
	'migrations'  => MigrationsCmd::class,
	'services'    => ServicesCmd::class,
	'routes'      => RoutesCmd::class,
	'auth-users'  => AuthUsersCmd::class,
	'cron'        => CronCmd::class,
	'jobs'        => JobsCmd::class,
	'settings'    => SettingsCmd::class,
	'doctor'      => DoctorCmd::class,
	'server'      => ServerCmd::class,
	'deploy'      => DeployCmd::class,
	'lang'        => LangCmd::class,
	'plugins'     => PluginsCmd::class,
	'revisions'   => RevisionsCmd::class,
	'maintenance' => MaintenanceCmd::class,
	'domains'     => DomainsCmd::class,
];
