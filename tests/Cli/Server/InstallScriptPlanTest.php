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

namespace OZONE\Tests\Cli\Server;

use OZONE\Core\Cli\Server\Enums\PackageManager;
use OZONE\Core\Cli\Server\InstallScriptPlan;
use OZONE\Core\Cli\Server\Provisioner;
use OZONE\Core\Cli\Utils\Requirements;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class InstallScriptPlanTest.
 *
 * The `install` script installs PHP and Node through the provisioner's own plans, written into it:
 * the section it holds is the one the provisioner writes today, and the script runs it as written.
 *
 * @internal
 */
#[CoversClass(InstallScriptPlan::class)]
#[CoversClass(Provisioner::class)]
final class InstallScriptPlanTest extends TestCase
{
	private const string SCRIPT = __DIR__ . '/../../../install';

	public function testTheScriptHoldsThePlansTheProvisionerWritesToday(): void
	{
		self::assertSame(
			InstallScriptPlan::section(),
			InstallScriptPlan::sectionOf((string) \file_get_contents(self::SCRIPT)),
			'The install script is behind the provisioner: run `make install-plan`.'
		);
	}

	public function testItsMinimumPhpIsComposerJsons(): void
	{
		self::assertStringContainsString(
			"\nMIN_PHP='" . Requirements::minPhpVersion() . "'\n",
			InstallScriptPlan::section()
		);
		self::assertSame('8.5', Requirements::minPhpVersion());
	}

	/**
	 * The machine's plan installs PHP's command line, never PHP-FPM, and Node through the
	 * provisioner's pinned repository and its major check.
	 */
	public function testTheMachinePlanIsTheProvisionersWithoutFpm(): void
	{
		$apt  = new Provisioner(PackageManager::APT, web_server: 'none', database: 'none', firewall: false, node: 22);
		$plan = \implode("\n", $apt->machinePlan(true)->commands());

		self::assertStringContainsString(PackageManager::APT->phpCliPackage(), $plan);
		self::assertStringNotContainsString(PackageManager::APT->phpFpmPackage(), $plan);
		self::assertStringContainsString(Provisioner::PHP_REPO_KEY_SHA256, $plan);
		self::assertStringContainsString(Provisioner::NODE_DEB_KEY_SHA256, $plan);
		self::assertStringContainsString('= 22 ||', $plan, 'the major is checked');

		$names = \array_map(static fn ($step) => $step->name, $apt->machinePlan(false)->steps());

		self::assertSame(['packages:refresh', 'node:repository', 'node', 'node:version'], $names);
	}

	public function testApplyingTheSectionTwiceChangesNothing(): void
	{
		$script = (string) \file_get_contents(self::SCRIPT);
		$once   = InstallScriptPlan::apply($script);

		self::assertSame($once, InstallScriptPlan::apply($once));
	}

	/**
	 * The script's own `oz_run`, run by bash: the mark becomes the major asked for.
	 */
	public function testTheScriptRunsAStepWithTheMajorAsked(): void
	{
		\preg_match('~^oz_run\(\) \{\n.*?^\}\n~ms', (string) \file_get_contents(self::SCRIPT), $m);

		self::assertNotEmpty($m, 'the script defines oz_run');

		$program = 'die() { echo "$*" >&2; exit 1; }' . "\n"
			. 'OZ_NODE_MAJOR_MARK=' . InstallScriptPlan::NODE_MAJOR_MARK . "\nNODE_MAJOR=22\n"
			. $m[0]
			. "oz_run node <<'OZ_STEP'\necho https://deb.nodesource.com/node_" . InstallScriptPlan::NODE_MAJOR_MARK . ".x\nOZ_STEP\n"
			. "oz_run fails <<'OZ_STEP'\nexit 3\nOZ_STEP\n";

		$out  = [];
		$code = 0;

		\exec('bash -c ' . \escapeshellarg($program) . ' 2>&1', $out, $code);

		self::assertSame(1, $code, 'a failing step stops the script');
		self::assertSame('https://deb.nodesource.com/node_22.x', $out[0] ?? null);
		self::assertStringContainsString('The step "fails" failed on: exit 3', \implode("\n", $out));
	}

	public function testAMajorThatIsNoNumberIsRefused(): void
	{
		$out  = [];
		$code = 0;

		\exec('bash ' . \escapeshellarg(self::SCRIPT) . ' --with-node=lts 2>&1', $out, $code);

		self::assertSame(1, $code);
		self::assertStringContainsString('--with-node takes a major version', \implode("\n", $out));
	}
}
