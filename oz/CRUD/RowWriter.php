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

namespace OZONE\Core\CRUD;

use Gobl\DBAL\Table;
use Gobl\ORM\Interfaces\ORMOptionsInterface;
use Gobl\ORM\ORM;
use Gobl\ORM\ORMController;
use Gobl\ORM\ORMEntity;
use Gobl\ORM\ORMOptions;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\NotFoundException;
use OZONE\Core\REST\RESTFulRelationsHelper;
use Throwable;

/**
 * Class RowWriter.
 *
 * Writes a row and its relations, in the row's own transaction: the one way OZone does it, whether
 * a REST request asks or code with no request does (a job, an automation). The form holds the
 * row's columns, and, under the name of each relation, what to write through it: an entry for a
 * one-to-one relation, a list of entries for a paginated one, each marked with
 * {@see ORMOptions::ATTACH_PARAM} or {@see ORMOptions::DELETE_PARAM} where it links or removes. The table's rules apply as they do to a request: each write is asked of the table's
 * CRUD handlers, under whoever is authenticated (a request's user, a run's), a relation that is not
 * writable is refused, and several rows of one table created through relations are a bulk create.
 */
final class RowWriter
{
	private readonly ORMController $controller;

	/**
	 * @param Table              $table      the row's table
	 * @param null|ORMController $controller the table's controller, when the caller holds one
	 */
	public function __construct(private readonly Table $table, ?ORMController $controller = null)
	{
		$this->controller = $controller ?? ORM::ctrl($table);
	}

	/**
	 * The table's controller the writes go through: its CRUD says what was done.
	 */
	public function controller(): ORMController
	{
		return $this->controller;
	}

	/**
	 * Creates a row and what its relations are given.
	 *
	 * @param array<string, mixed>|ORMOptionsInterface $form the columns and the relations' entries
	 *
	 * @throws InvalidFormException when a relation's entry is refused
	 * @throws Throwable
	 */
	public function create(array|ORMOptionsInterface $form): ORMEntity
	{
		$options = self::options($form);

		return ORM::getDatabase($this->table->getNamespace())->runInTransaction(
			function () use ($options): ORMEntity {
				$entity = $this->controller->addItem($options->getFormData($this->table));

				new RESTFulRelationsHelper($this->table)->processRelations($entity, $options, false);

				return $entity;
			}
		);
	}

	/**
	 * Updates the one row the filters find, and writes what its relations are given. A form naming
	 * none of the row's columns updates only its relatives: the row itself is not updated (the ORM
	 * would refuse an update of no field), and its update rule still says whether it may be changed
	 * through them.
	 *
	 * @param array<array-key, mixed>|ORMOptionsInterface $filters the row's filters, or options
	 *                                                             holding both filters and form
	 * @param array<string, mixed>                        $form    the columns and the relations'
	 *                                                             entries, with array filters
	 *
	 * @throws NotFoundException    when no row is found
	 * @throws InvalidFormException when a relation's entry is refused
	 * @throws Throwable
	 */
	public function update(array|ORMOptionsInterface $filters, array $form = []): ORMEntity
	{
		$options = $filters instanceof ORMOptionsInterface
			? $filters
			: new ORMOptions()->setFilters($filters)->setFormData($form);

		return ORM::getDatabase($this->table->getNamespace())->runInTransaction(
			function () use ($options): ORMEntity {
				if (empty($options->getFormData($this->table))) {
					$this->controller->getCRUD()->assertUpdate(ORM::query($this->table), []);

					$entity = $this->controller->getItem($options);
				} else {
					$entity = $this->controller->updateOneItem($options);
				}

				if (!$entity) {
					throw new NotFoundException();
				}

				new RESTFulRelationsHelper($this->table)->processRelations($entity, $options, true);

				return $entity;
			}
		);
	}

	/**
	 * Options holding a form.
	 *
	 * @param array<string, mixed>|ORMOptionsInterface $form
	 */
	private static function options(array|ORMOptionsInterface $form): ORMOptionsInterface
	{
		return $form instanceof ORMOptionsInterface ? $form : new ORMOptions()->setFormData($form);
	}
}
