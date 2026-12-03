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

use Kli\KliArgs;
use Override;
use OZONE\Core\Cli\Command;

/**
 * Class AfterCreateCmd.
 *
 * The after-create step of the fixture package: writes down that it ran, in which project, and what
 * it was given, so a test reads it back.
 */
final class AfterCreateCmd extends Command
{
	/**
	 * The file the step writes, at the project's root.
	 */
	public const string RECORD = 'after-create.json';

	public function record(KliArgs $args): void
	{
		\file_put_contents(
			OZ_PROJECT_DIR . self::RECORD,
			\json_encode(['word' => $args->get('word')], \JSON_THROW_ON_ERROR)
		);
	}

	#[Override]
	protected function describe(): void
	{
		$this->description('The fixture plugin\'s after-create step.');

		$record = $this->action('record', 'Write down what this step was given.');
		$record->option('word', 'w')
			->description('A word handed on from the command line.')
			->string();
		$record->handler($this->record(...));
	}
}
