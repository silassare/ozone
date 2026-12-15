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

use Gobl\DBAL\Collections\Collection;
use Gobl\DBAL\Collections\CollectionFactory;
use Gobl\DBAL\Interfaces\RDBMSInterface;
use Gobl\ORM\Interfaces\ORMOptionsInterface;
use Gobl\ORM\ORM;
use Gobl\ORM\ORMResults;
use Override;
use OZONE\Core\Collections\Interfaces\EntityCollectionsProviderInterface;
use OZONE\Core\CRUD\Interfaces\ReadRulesOptOutInterface;

/**
 * Two collections of the boards: `everything`, which asks for every row and is kept to the reader's
 * by the table's read rules, and `listing`, which opts out of them with its reason.
 */
final class BoardsCollections implements EntityCollectionsProviderInterface
{
	#[Override]
	public static function register(RDBMSInterface $db): void
	{
		$boards = $db->getTableOrFail('boards');
		$all    = static fn (): ORMResults => ORM::query($boards)->find();

		$boards->addCollection(new CollectionFactory('everything', $all));
		$boards->addCollection(new class('listing', $all) extends Collection implements ReadRulesOptOutInterface {
			/** @var callable(): ORMResults */
			private $all;

			public function __construct(string $name, callable $all)
			{
				parent::__construct($name);

				$this->all = $all;
			}

			#[Override]
			public function getItems(ORMOptionsInterface $options): ORMResults
			{
				return ($this->all)();
			}

			#[Override]
			public function readRulesOptOutReason(): string
			{
				return 'The listing of every board is public by design.';
			}
		});
	}
}
