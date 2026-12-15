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

namespace OZONE\Core\Cli\Deploy;

use OZONE\Core\Exceptions\RuntimeException;

/**
 * Class CiCheckStep.
 *
 * A check of a project's CI, run after its PHP tests: a command, and the setup it needs first when it
 * needs one (an action of the CI's, with its inputs).
 */
final readonly class CiCheckStep
{
	/**
	 * @param string                                $name  what the CI shows it as
	 * @param string                                $run   the shell commands, run from the project's root
	 * @param null|string                           $uses  an action run before it, such as `actions/setup-node@v4`
	 * @param array<string, bool|float|int|string> $with  the inputs of that action
	 */
	public function __construct(
		public string $name,
		public string $run,
		public ?string $uses = null,
		public array $with = [],
	) {
		if ('' === \trim($name) || '' === \trim($run)) {
			throw new RuntimeException('A CI check step needs a name and a command.');
		}

		if (null === $uses && [] !== $with) {
			throw new RuntimeException(\sprintf('The CI check step "%s" has inputs for no action.', $name));
		}
	}

	/**
	 * Its steps in a GitHub workflow, indented for a job's `steps` list: every value a JSON string,
	 * which YAML reads as the same string, whatever it holds.
	 */
	public function toGithubYaml(): string
	{
		$q     = static fn (bool|float|int|string $value): string => \json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
		$lines = [];

		if (null !== $this->uses) {
			$lines[] = '      - name: ' . $q('Set up: ' . $this->name);
			$lines[] = '        uses: ' . $q($this->uses);

			if ([] !== $this->with) {
				$lines[] = '        with:';

				foreach ($this->with as $key => $value) {
					$lines[] = '          ' . $q((string) $key) . ': ' . $q($value);
				}
			}

			$lines[] = '';
		}

		$lines[] = '      - name: ' . $q($this->name);
		$lines[] = '        run: ' . $q($this->run);

		return \implode("\n", $lines);
	}
}
