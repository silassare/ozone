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

namespace __PLH_NAMESPACE__;

use Gobl\CRUD\CRUDEventProducer;
use Gobl\CRUD\Events\BeforeCreateFlush;
use Gobl\DBAL\Table;
use Override;
use OZONE\Core\CRUD\AccessReader;
use OZONE\Core\CRUD\BaseHandler;
use OZONE\Core\Roles\Enums\Role;

/**
 * Boards kept to their owners, an administrator reading every one, and cards kept to the boards
 * of their reader: row scopes, forced values, denied columns and a checked foreign key, as a
 * project declares them.
 */
final class RowRulesCrudHandler extends BaseHandler
{
	public function __construct(Table $table)
	{
		$mine = ['owner_id', 'eq', AccessReader::ID];

		if ('boards' === $table->getName()) {
			foreach (['read', 'read_all', 'update', 'delete'] as $action) {
				$this->grant($action)->signedIn()->rows($mine)->deny(['owner_id']);
				$this->grant($action)->roles([Role::ADMIN->value]);
			}

			$this->grant('create')->signedIn()->set(['owner_id' => AccessReader::ID]);
		} else {
			$on_mine = ['via' => 'board', 'rows' => $mine];

			$this->grant('read')->signedIn()->rows($on_mine);
			$this->grant('read_all')->signedIn()->rows($on_mine);
			$this->grant('create')->signedIn()->check(['board_id']);
		}

		parent::__construct($table);
	}

	/**
	 * A board's stamp is the server's to fill, never the client's: marked so in the schema, and
	 * filled here on create.
	 */
	#[Override]
	protected function listen(): void
	{
		parent::listen();

		if ('boards' === $this->table->getName()) {
			$this->withCrud(static function (CRUDEventProducer $crud): void {
				$crud->onBeforeCreateFlush(static fn (BeforeCreateFlush $ev) => $ev->setField('stamp', 'server'));
			});
		}
	}

	#[Override]
	public static function register(): void
	{
		new self(db()->getTableOrFail('boards'));
		new self(db()->getTableOrFail('cards'));
	}
}
