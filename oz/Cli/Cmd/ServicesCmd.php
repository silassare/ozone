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

use Gobl\DBAL\Table;
use Kli\KliArgs;
use Kli\Table\KliTable;
use Override;
use OZONE\Core\App\Settings;
use OZONE\Core\Cli\Command;
use OZONE\Core\Cli\Utils\ServiceGenerator;
use OZONE\Core\Cli\Utils\Utils;
use OZONE\Core\REST\RESTFulService;
use OZONE\Core\REST\ServiceExport;
use PHPUtils\Str;

/**
 * Class ServicesCmd.
 *
 * `generate` writes a {@see RESTFulService} for a table and enables it; `export` lists what the
 * enabled ones answer, which is what a client's build types its rows from
 * ({@see ServiceExport}) -- the twin of `oz routes export`, which says where they are called.
 */
final class ServicesCmd extends Command
{
	#[Override]
	protected function describe(): void
	{
		$this->description('Manage your project services.');

		$class_name_reg      = '~^[a-zA-Z_][a-zA-Z0-9_]*$~';
		$base_path_reg       = '~^/[a-zA-Z0-9_-]+(/[a-zA-Z0-9_-]+)*$~';

		// action: generate service for a table
		$generate = $this->action('generate', 'Generate service for a table in the database.');

		$generate->option('base-path', 'p', [], 1)
			->required()
			->prompt(true, 'The service url base path')
			->description('The service url base path, e.g. "/users" for "https://example.com/users".')
			->string()
			->pattern($base_path_reg, \sprintf(
				'The service url base path is invalid, required pattern: "%s"',
				\trim($base_path_reg, $base_path_reg[0])
			));

		$generate->option('table', 't', [], 2)
			->required()
			->prompt(true, 'The table name')
			->description('The table name.')
			->string()
			->pattern(Table::NAME_REG, \sprintf(
				'The table name is invalid, required pattern: "%s"',
				Table::NAME_PATTERN
			));

		$generate->option('class', 'c', [], 3)
			->prompt(true, 'The service class name')
			->description('The service class name.')
			->string()
			->pattern($class_name_reg, \sprintf(
				'The service class name is invalid, required pattern: "%s"',
				\trim($class_name_reg, $class_name_reg[0])
			))
			->def('');

		// Offset 4 was --override, gone since the base is rewritten and the service never is: the
		// later offsets keep their place, so a command written for them still means the same.
		$generate->option('out-dir', 'd', [], 5)
			->description('The service class output directory.')
			->path()
			->dir();

		$generate->option('name', 'n', [], 6)
			->description(
				'The service\'s stable name, which its routes are named after and clients use;'
					. ' from the base path by default ("/shop/orders" gives "shop.orders").'
			)
			->string()
			->pattern(RESTFulService::SERVICE_NAME_REG, \sprintf(
				'The service name is invalid, required pattern: "%s"',
				\trim(RESTFulService::SERVICE_NAME_REG, RESTFulService::SERVICE_NAME_REG[0])
			))
			->def('');

		$generate->handler($this->generate(...));

		$export = $this->action(
			'export',
			'Export what each REST service of the API answers, for clients to type it.'
		);
		self::withJsonSupport($export);
		self::withScopeOption($export);
		$export->handler($this->export(...));
	}

	/**
	 * Generate service for a table in the database.
	 */
	private function generate(KliArgs $args): void
	{
		Utils::assertProjectLoaded();

		$table_name    = (string) $args->get('table');
		$base_path     = (string) $args->get('base-path');
		$service_class = (string) $args->get('class');
		$output_dir    = (string) $args->get('out-dir');
		$service_name  = (string) $args->get('name');

		$db = db();

		$db->assertHasTable($table_name);

		/** @var Table $table */
		$table = $db->getTable($table_name);

		if (empty($service_class)) {
			$service_class = Str::toClassName($table->getName() . '_service');
		}

		if ('' === $service_name) {
			$service_name = ServiceGenerator::defaultName($base_path);
		}

		$p_ns              = Settings::get('oz.config', 'OZ_PROJECT_NAMESPACE');
		$service_namespace = \sprintf('%s\Services', $p_ns);

		$generator = new ServiceGenerator($db);
		$info      = $generator->generateClass(
			$table,
			$service_namespace,
			$service_class,
			$base_path,
			$service_name,
			'',
			// Nothing said is nothing passed: the generator answers for its own default.
			'' !== $output_dir ? $output_dir : null
		);

		Settings::set('oz.routes.api', $info['provider'], true, null, false);

		$cli = $this->getCli();

		$cli->success(\sprintf(
			'service "%s" (%s) generated for "%s => %s": %s',
			$service_class,
			$service_name,
			$base_path,
			$table_name,
			$info['base']
		));

		if ($info['extension_written']) {
			$cli->info(\sprintf('service class written, yours to extend: %s', $info['extension']));
		} elseif (!$info['extension_extends_base']) {
			$cli->warn(\sprintf(
				'%s was kept as it is and does not extend %s: make it extend the base, or the base is unused.',
				$info['extension'],
				$service_namespace . '\\Base\\' . $service_class
			));
		}
	}

	/**
	 * Exports what each REST service of the API answers: the root scope's, or the one `--scope` names.
	 */
	private function export(KliArgs $args): void
	{
		Utils::assertProjectLoaded();

		$services = self::inScopeFromArgs($args, static fn (): array => ServiceExport::of());
		$cli      = $this->getCli();

		if ($args->get('json')) {
			$cli->writeJson(['services' => $services]);
		}

		$table = new KliTable();

		$table->addHeader('Name', 'name')->alignLeft();
		$table->addHeader('Answers', 'entity')->alignLeft();
		$table->addHeader('Key', 'key')->alignLeft();
		$table->addHeader('Actions', 'actions')->alignLeft();
		$table->addRows(\array_map(static fn (array $service): array => [
			'name'    => $service['name'],
			'entity'  => $service['entity'],
			'key'     => $service['key'],
			'actions' => \implode(', ', $service['actions']),
		], $services));

		$cli->writeLn((string) $table, false);
		$cli->info(\sprintf('%d REST service(s).', \count($services)));
	}
}
