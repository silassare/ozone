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

namespace OZONE\Core\Cli\Cmd;

use Kli\KliArgs;
use Override;
use OZONE\Core\Cli\Command;
use OZONE\Core\Lang\Polyglot;

/**
 * Class LangCmd.
 *
 * The API sends message keys, never text: a client translates them itself, from the catalogs this
 * command exports.
 */
final class LangCmd extends Command
{
	/**
	 * Exports the catalogs of the enabled languages, merged as the server reads them.
	 */
	public function export(KliArgs $args): void
	{
		$export = Polyglot::exportCatalogs((bool) $args->get('origins'));
		$cli    = $this->getCli();
		$failed = [] !== $export['errors'];

		// A text that does not parse is a mistake in a catalog: the export fails, saying where.
		if ($args->get('json')) {
			$cli->writeJson($export, !$failed, $failed ? 1 : 0, $failed ? 'OZ_LANG_CATALOG_INVALID' : '');
		}

		foreach ($export['errors'] as $error) {
			$cli->warn(\sprintf('%s %s: %s', $error['lang'], $error['key'], $error['reason']));
		}

		$cli->info(\sprintf('Default language: %s', $export['default']));

		foreach ($export['catalogs'] as $lang => $catalog) {
			if ([] === $catalog) {
				$cli->warn(\sprintf('%s: enabled, but no catalog (every text falls back to the default)', $lang));

				continue;
			}

			$cli->writeLn(\sprintf('%s: %d entries', $lang, \count($catalog)));
		}

		if ([] !== $export['filters']) {
			$cli->writeLn(\sprintf('Filters: %s', \implode(', ', $export['filters'])));
		}

		if ($failed) {
			$cli->error(\sprintf('%d text(s) do not follow the message syntax.', \count($export['errors'])), true, 1);
		}
	}

	/**
	 * Lists every language the list names, switched on or off.
	 */
	public function list(KliArgs $args): void
	{
		$languages = Polyglot::listLanguages();
		$cli       = $this->getCli();

		if ($args->get('json')) {
			$cli->writeJson(['languages' => $languages]);
		}

		foreach ($languages as $language) {
			$cli->writeLn(\sprintf(
				'%-8s %-4s %s%s%s',
				$language['lang'],
				$language['dir'],
				$language['enabled'] ? 'enabled' : 'off',
				$language['default'] ? ', the default' : '',
				$language['catalog'] ? '' : ', no catalog'
			));
		}
	}

	#[Override]
	protected function describe(): void
	{
		$this->description('Manage the translation catalogs.');

		$export = $this->action(
			'export',
			'Export the catalogs of the enabled languages, merged as the server reads them.'
		);
		self::withJsonSupport($export);
		$export->option('origins', 'o')
			->description('Also say where each text comes from (ozone, a plugin, the project), and the locked keys.')
			->bool()
			->def(false);
		$export->handler($this->export(...));

		$list = $this->action(
			'list',
			'List every language the list names, switched on or off, with its direction and whether it has a catalog.'
		);
		self::withJsonSupport($list);
		$list->handler($this->list(...));
	}
}
