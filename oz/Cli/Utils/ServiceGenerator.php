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

namespace OZONE\Core\Cli\Utils;

use Gobl\DBAL\Interfaces\RDBMSInterface;
use Gobl\DBAL\Table;
use Gobl\ORM\Generators\CSGeneratorORM;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\FS\FS;
use OZONE\Core\FS\Templates;
use OZONE\Core\REST\Enums\RESTFulAction;

/**
 * Class ServiceGenerator.
 */
class ServiceGenerator
{
	/**
	 * ServiceGenerator constructor.
	 */
	public function __construct(
		private RDBMSInterface $db,
	) {}

	/**
	 * The name a service gets from its base path when none is given: `/shop/orders` gives
	 * `shop.orders`, `/order-items` gives `order_items`. Never the table's name, which a client would
	 * then see.
	 */
	public static function defaultName(string $base_path): string
	{
		return \str_replace(['/', '-'], ['.', '_'], \strtolower(\trim($base_path, '/')));
	}

	/**
	 * Writes a table's service as two classes, as gobl writes the ORM's: a base declaring what the
	 * service answers, rewritten every time and marked generated with its source, and the service
	 * itself, extending it, written once and never again, so what a project adds to it stays.
	 *
	 * @param Table       $table             the table
	 * @param string      $service_namespace the service class namespace; the base is in its `Base`
	 * @param string      $service_class     the service class name, the base's too
	 * @param string      $base_path         the service url base path
	 * @param string      $service_name      the stable name (RESTFulService::SERVICE_NAME)
	 * @param string      $header            the header to add at the top of both class files
	 * @param null|string $output_dir        the directory of the service class, the base in its `Base`;
	 *                                       the project's `Services` directory when null
	 * @param null|string $source            what the service is generated from, which the base names;
	 *                                       the table when null
	 * @param null|list<RESTFulAction|string> $actions the actions the service answers, every other one
	 *                                                 off; every action when null
	 *
	 * @return array{provider: string, base: string, extension: string, extension_written: bool,
	 *               extension_extends_base: bool} the service class, the paths written, whether the
	 *                                             service class was written now, and whether it
	 *                                             extends the base (one written before the split
	 *                                             does not)
	 */
	public function generateClass(
		Table $table,
		string $service_namespace,
		string $service_class,
		string $base_path,
		string $service_name,
		string $header = '',
		?string $output_dir = null,
		?string $source = null,
		?array $actions = null
	): array {
		// What this parameter's own docblock promises: the project's `Services` directory when the
		// caller names none, created if it is not there.
		$output_dir ??= app()->getSourcesDir()
			->cd('Services', true)
			->getRoot();

		$fm = FS::fromRoot();

		$fm->filter()
			->isDir()
			->isWritable()
			->assert($output_dir);

		$dir       = $fm->cd($output_dir);
		$base_path = \trim($base_path, '/');
		$inject    = $this->describe($table, $service_namespace, $service_class, $base_path, $service_name, $header, $source, $actions);
		$base_file = $dir->cd('Base', true)->resolve($service_class . '.php');
		$ext_file  = $dir->resolve($service_class . '.php');

		\file_put_contents($base_file, Templates::compile('oz://~core~/gen/gobl/php/MyServiceBase.php.blate', $inject));

		$written = !\file_exists($ext_file);

		if ($written) {
			\file_put_contents($ext_file, Templates::compile('oz://~core~/gen/gobl/php/MyService.php.blate', $inject));
		}

		return [
			'provider'               => $inject['service']['fqn'],
			'base'                   => $base_file,
			'extension'              => $ext_file,
			'extension_written'      => $written,
			'extension_extends_base' => \str_contains(
				(string) \file_get_contents($ext_file),
				'extends ' . $inject['service']['base_ref']
			),
		];
	}

	/**
	 * The base class of a table's service as {@see self::generateClass()} writes it: what a check
	 * compares the file on disk with.
	 *
	 * @param null|list<RESTFulAction|string> $actions
	 */
	public function baseContent(
		Table $table,
		string $service_namespace,
		string $service_class,
		string $base_path,
		string $service_name,
		string $header = '',
		?string $source = null,
		?array $actions = null
	): string {
		return Templates::compile(
			'oz://~core~/gen/gobl/php/MyServiceBase.php.blate',
			$this->describe($table, $service_namespace, $service_class, \trim($base_path, '/'), $service_name, $header, $source, $actions)
		);
	}

	/**
	 * What the templates are given.
	 */
	private function describe(
		Table $table,
		string $service_namespace,
		string $service_class,
		string $base_path,
		string $service_name,
		string $header,
		?string $source,
		?array $actions
	): array {
		if (!$table->hasPrimaryKeyConstraint()) {
			throw new RuntimeException(\sprintf('There is no primary key in the table "%s".', $table->getName()));
		}

		if (!$table->hasSinglePKColumn()) {
			throw new RuntimeException(\sprintf(
				'Table "%s" has more than one column in primary key while expecting 1.'
					. ' You can generate service only for tables with one column as primary key.',
				$table->getName()
			));
		}

		$og = new CSGeneratorORM($this->db);

		$og->ignorePrivateTables(false);
		$og->ignorePrivateColumns(false);

		$inject              = $og->describeTable($table);
		$inject['oz_header'] = $header;
		$inject['service']   = [
			'path'           => $base_path,
			'name'           => $service_name,
			'namespace'      => $service_namespace,
			'class'          => $service_class,
			'fqn'            => $service_namespace . '\\' . $service_class,
			'base_namespace' => $service_namespace . '\\Base',
			'base_ref'       => 'Base\\' . $service_class,
			'source'         => $source ?? \sprintf('the table "%s"', $table->getName()),
			'actions'        => null === $actions ? [] : self::actionsSwitches($actions),
		];

		return $inject;
	}

	/**
	 * Every action of a service, on when listed and off otherwise, in the enum's order.
	 *
	 * @param list<RESTFulAction|string> $actions
	 *
	 * @return list<array{name: string, on: string}>
	 *
	 * @throws RuntimeException when an entry names no action
	 */
	private static function actionsSwitches(array $actions): array
	{
		$on = [];

		foreach ($actions as $action) {
			$case = $action instanceof RESTFulAction ? $action : RESTFulAction::tryFrom($action);

			if (null === $case) {
				throw new RuntimeException(\sprintf(
					'"%s" is no action of a service: %s.',
					$action,
					\implode(', ', \array_column(RESTFulAction::cases(), 'value'))
				));
			}

			$on[$case->value] = true;
		}

		$out = [];

		foreach (RESTFulAction::cases() as $case) {
			$out[] = ['name' => $case->value, 'on' => isset($on[$case->value]) ? 'true' : 'false'];
		}

		return $out;
	}
}
