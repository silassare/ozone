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

namespace OZONE\Core\Cli\Server;

use OZONE\Core\Cli\Server\Enums\PackageManager;
use OZONE\Core\Cli\Utils\Requirements;
use OZONE\Core\Exceptions\RuntimeException;

/**
 * Class InstallScriptPlan.
 *
 * The part of OZone's `install` script that installs PHP and Node, written from
 * {@see Provisioner::machinePlan()}: the script runs before any PHP is there to build a plan, so the
 * plan is built here, written into the script between two marker lines, and held to this class by a
 * test. Installing PHP and Node is written once, in the provisioner, and the script carries its
 * output, never a copy kept by hand.
 *
 * Per package manager, the section declares `oz_plan_refresh_<pm>`, `oz_plan_php_<pm>` and
 * `oz_plan_node_<pm>`, each a list of `oz_step` and `oz_run` calls the script defines, and
 * `oz_php_binary_<pm>`, the command PHP is installed as; with `MIN_PHP` and
 * `OZ_REQUIRED_EXTENSIONS`, read from OZone's `composer.json`.
 *
 * The Node major is the script's argument: the plan is built for {@see self::NODE_MAJOR_MARK}, which
 * the script replaces in each command with the major asked for. That the mark stands for the major
 * and for nothing else is proved when the section is built: the plan built for another major must
 * be the first one with the mark replaced.
 */
final class InstallScriptPlan
{
	public const string BEGIN = '# >>> the plans of OZone\'s provisioner, written by `make install-plan`: do not edit by hand';
	public const string END   = '# <<< the plans of OZone\'s provisioner';

	/** The Node major the plan is built for, replaced by the script. */
	public const int NODE_MAJOR_MARK = 4242424;

	/** The package managers the script installs with: those a provision knows. */
	public const array MANAGERS = [PackageManager::APT, PackageManager::APK, PackageManager::DNF, PackageManager::PACMAN];

	private const string HEREDOC = 'OZ_STEP';

	/**
	 * The section, its marker lines included.
	 */
	public static function section(): string
	{
		$out = [
			self::BEGIN,
			'MIN_PHP=' . \escapeshellarg(Requirements::minPhpVersion()),
			'OZ_REQUIRED_EXTENSIONS=' . \escapeshellarg(\implode(' ', Requirements::extensions(false))),
			'OZ_NODE_MAJOR_MARK=' . self::NODE_MAJOR_MARK,
			'OZ_PLAN_MANAGERS=' . \escapeshellarg(\implode(' ', \array_map(
				static fn (PackageManager $m) => $m->value,
				self::MANAGERS
			))),
		];

		foreach (self::MANAGERS as $manager) {
			$php  = self::provisioner($manager, null)->machinePlan(true);
			$node = self::provisioner($manager, self::NODE_MAJOR_MARK)->machinePlan(false);

			self::assertMarkIsTheMajor($manager, $node);

			$out[] = \sprintf('oz_php_binary_%s() { echo %s; }', $manager->value, \escapeshellarg($manager->phpBinary()));
			$out[] = self::fn('oz_plan_refresh_' . $manager->value, $php, static fn (string $name) => 'packages:refresh' === $name);
			$out[] = self::fn('oz_plan_php_' . $manager->value, $php, static fn (string $name) => 'packages:refresh' !== $name);
			$out[] = self::fn('oz_plan_node_' . $manager->value, $node, static fn (string $name) => 'packages:refresh' !== $name);
		}

		$out[] = self::END;

		return \implode("\n", $out) . "\n";
	}

	/**
	 * A script with its section written again.
	 *
	 * @throws RuntimeException when the script has no section, or more than one
	 */
	public static function apply(string $script): string
	{
		$begin = \strpos($script, self::BEGIN . "\n");
		$end   = \strpos($script, self::END . "\n");

		if (
			false === $begin
			|| false === $end
			|| $end < $begin
			|| 1 !== \substr_count($script, self::BEGIN)
			|| 1 !== \substr_count($script, self::END)
		) {
			throw new RuntimeException('The install script must hold the provisioner\'s section once, between its two marker lines.');
		}

		return \substr($script, 0, $begin) . self::section() . \substr($script, $end + \strlen(self::END) + 1);
	}

	/**
	 * The section a script holds, its marker lines included; null when it holds none.
	 */
	public static function sectionOf(string $script): ?string
	{
		$begin = \strpos($script, self::BEGIN . "\n");
		$end   = \strpos($script, self::END . "\n");

		if (false === $begin || false === $end || $end < $begin) {
			return null;
		}

		return \substr($script, $begin, $end + \strlen(self::END) + 1 - $begin);
	}

	private static function provisioner(PackageManager $manager, ?int $node): Provisioner
	{
		return new Provisioner(
			$manager,
			web_server: 'none',
			database: 'none',
			firewall: false,
			node: $node,
			db_admin: false,
		);
	}

	/**
	 * A function running the steps of a plan a filter keeps.
	 *
	 * @param callable(string):bool $keep
	 */
	private static function fn(string $name, ProvisionPlan $plan, callable $keep): string
	{
		$lines = [$name . '() {'];

		foreach ($plan->steps() as $step) {
			if (!$keep($step->name)) {
				continue;
			}

			$lines[] = \sprintf("\toz_step %s %s", \escapeshellarg($step->name), \escapeshellarg($step->reason));

			foreach ($step->commands as $command) {
				if (\in_array(self::HEREDOC, \explode("\n", $command), true)) {
					throw new RuntimeException(\sprintf(
						'A command of the step "%s" holds a line "%s", which ends the script\'s heredoc.',
						$step->name,
						self::HEREDOC
					));
				}

				$lines[] = \sprintf("\toz_run %s <<'%s'", \escapeshellarg($step->name), self::HEREDOC);
				$lines[] = $command;
				$lines[] = self::HEREDOC;
			}
		}

		// A function with no step still has a body.
		$lines[] = "\t:";
		$lines[] = '}';

		return \implode("\n", $lines);
	}

	/**
	 * Proves that the mark is the major and nothing else, by building the plan for another major.
	 */
	private static function assertMarkIsTheMajor(PackageManager $manager, ProvisionPlan $marked): void
	{
		$other    = 7;
		$expected = self::provisioner($manager, $other)->machinePlan(false)->commands();
		$replaced = \array_map(
			static fn (string $command) => \str_replace((string) self::NODE_MAJOR_MARK, (string) $other, $command),
			$marked->commands()
		);

		if ($replaced !== $expected) {
			throw new RuntimeException(\sprintf(
				'The Node plan for %s does not hold the major only where the mark %d is.',
				$manager->value,
				self::NODE_MAJOR_MARK
			));
		}
	}
}
