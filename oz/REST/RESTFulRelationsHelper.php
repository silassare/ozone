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

namespace OZONE\Core\REST;

use Gobl\DBAL\Relations\Interfaces\RelationInterface;
use Gobl\DBAL\Relations\Relation;
use Gobl\DBAL\Relations\VirtualRelation;
use Gobl\DBAL\Table;
use Gobl\ORM\Exceptions\ORMQueryException;
use Gobl\ORM\Interfaces\ORMOptionsInterface;
use Gobl\ORM\ORM;
use Gobl\ORM\ORMEntity;
use Gobl\ORM\ORMResults;
use OZONE\Core\Exceptions\BadRequestException;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Exceptions\InvalidFormException;
use Throwable;

/**
 * Class RESTFulRelationsHelper.
 *
 * @internal
 */
final class RESTFulRelationsHelper
{
	/**
	 * RESTFulRelationsHelper constructor.
	 */
	public function __construct(private readonly Table $table) {}

	/**
	 * Asserts that the given relation is not private.
	 *
	 * @throws ForbiddenException
	 */
	public static function assertNotPrivateRelation(RelationInterface $r): void
	{
		if ($r->isPrivate()) {
			throw new ForbiddenException(null, [
				'_message'  => 'Attempt to access private relations.',
				'_relation' => $r->getName(),
			]);
		}
	}

	/**
	 * Make sure to load non-paginated relations for a single entity.
	 *
	 * @throws BadRequestException|ForbiddenException
	 */
	public function entityNonPaginatedRelations(ORMEntity $entity, RESTFulAPIRequest $req): array
	{
		$query_relations = $req->getRequestedRelations();
		$results         = [];

		if (!empty($query_relations)) {
			$list = $this->resolveRelations($query_relations, false);

			/** @var Relation[] $relations */
			$relations = $list[Relation::class] ?? [];

			/** @var VirtualRelation[] $v_relations */
			$v_relations = $list[VirtualRelation::class] ?? [];

			foreach ($relations as $name => $rel) {
				$results[$name] = ORM::ctrl($rel->getTargetTable())->getRelative($entity, $rel);
			}

			foreach ($v_relations as $name => $rel) {
				$results[$name] = $rel->getController()->get($entity, $req);
			}
		}

		return $results;
	}

	/**
	 * Make sure to load non-paginated relations for a list of entities.
	 *
	 * @param ORMEntity[] $entities
	 *
	 * @throws BadRequestException|ForbiddenException
	 */
	public function entitiesNonPaginatedRelations(array $entities, RESTFulAPIRequest $req): array
	{
		$query_relations = $req->getRequestedRelations();
		$results         = [];

		if (!empty($query_relations)) {
			$list = $this->resolveRelations($query_relations, false);

			/** @var Relation[] $relations */
			$relations = $list[Relation::class] ?? [];

			/** @var VirtualRelation[] $v_relations */
			$v_relations = $list[VirtualRelation::class] ?? [];

			foreach ($relations as $name => $rel) {
				// resolveRelations(allow_paginated: false) guarantees every relation here is
				// non-paginated (non-multiple), so getRelativeBatch is always the right method.
				$batch = ORM::ctrl($rel->getTargetTable())->getRelativeBatch($entities, $rel);

				foreach ($entities as $entity) {
					$results[$name][$entity->toIdentityKey()] = $batch[$entity->toIdentityKey()] ?? null;
				}
			}

			foreach ($v_relations as $name => $rel) {
				$batch = $rel->getController()->getBatch($entities, $req);

				foreach ($entities as $entity) {
					$results[$name][$entity->toIdentityKey()] = $batch[$entity->toIdentityKey()] ?? null;
				}
			}
		}

		return $results;
	}

	/**
	 * Gets a relation items list.
	 *
	 * @param Relation          $relation       The relation
	 * @param ORMEntity         $entity         The entity for which we want the relation items
	 * @param RESTFulAPIRequest $req            The request object
	 * @param bool              $scoped_filters Whether to scope filters to the relation name
	 *
	 * @throws Throwable
	 */
	public function getRelationItemsList(
		Relation $relation,
		ORMEntity $entity,
		RESTFulAPIRequest $req,
		bool $scoped_filters = true
	): ?ORMResults {
		$req = $scoped_filters ? $req->createScopedInstance($relation->getName()) : $req;

		return ORM::ctrl($relation->getTargetTable())->getAllRelatives($entity, $relation, $req);
	}

	/**
	 * Get relation item.
	 */
	public function getRelationItem(Relation $relation, ORMEntity $entity): mixed
	{
		return ORM::ctrl($relation->getTargetTable())->getRelative($entity, $relation);
	}

	/**
	 * Creates, patches or delete relations.
	 *
	 * @throws InvalidFormException
	 */
	public function processRelations(ORMEntity $entity, ORMOptionsInterface $req, bool $patch): void
	{
		$table = $this->table;

		/** @var array<RelationInterface> $relations */
		$relations = [
			...$table->getRelations(false),
			...$table->getVirtualRelations(false),
		];

		// A relation to a private table is never written through its host either: a payload for it
		// is refused, naming it, rather than dropped without a word.
		foreach ([...$table->getRelations(), ...$table->getVirtualRelations()] as $relation) {
			if ($relation->isPrivate() && !empty($req->getFormField($relation->getName()))) {
				throw new InvalidFormException('OZ_RELATION_NOT_WRITABLE', [
					'relation' => $relation->getName(),
					'_reason'  => 'A relation to a private table is not written through its host.',
				]);
			}
		}

		// A relation read like any other and never written through its host: a payload for it is
		// refused as a payload of the wrong shape is, before any relation is written.
		foreach ($relations as $relation) {
			if (!$relation->isWritable() && !empty($req->getFormField($relation->getName()))) {
				throw new InvalidFormException('OZ_RELATION_NOT_WRITABLE', ['relation' => $relation->getName()]);
			}
		}

		if (!$patch) {
			$this->assertBulkCreates($relations, $req);
		}

		foreach ($relations as $relation) {
			$relation_name    = $relation->getName();
			$relation_payload = $req->getFormField($relation_name);

			if (!empty($relation_payload)) {
				if ($relation->isPaginated()) {
					if (!\is_array($relation_payload)) {
						throw new InvalidFormException(
							'OZ_RELATION_IS_PAGINATED_ARRAY_OF_ARRAY_EXPECTED',
							['relation' => $relation_name]
						);
					}

					foreach ($relation_payload as $rel_entry) {
						if (empty($rel_entry)) {
							continue;
						}

						if (!\is_array($rel_entry)) {
							throw new InvalidFormException(
								'OZ_RELATION_IS_PAGINATED_ARRAY_OF_ARRAY_EXPECTED',
								['relation' => $relation_name]
							);
						}

						$this->processRelative($relation, $entity, $rel_entry, $patch);
					}
				} else {
					$rel_entry = $relation_payload;

					if (!\is_array($rel_entry)) {
						throw new InvalidFormException(
							'OZ_RELATION_ARRAY_EXPECTED',
							['relation' => $relation_name]
						);
					}

					$this->processRelative($relation, $entity, $rel_entry, $patch);
				}
			}
		}
	}

	/**
	 * Several rows of one table created through relations in one request are a bulk create of that
	 * table: asked for once (`{morph type}.create_bulk`, administrators only by default) and capped by
	 * `OZ_DB_CREATE_BULK_MAX_ITEMS`, before any row is written. Each row is still a create of its own.
	 * A linked record (`ATTACH_PARAM`) is no create; a virtual relation's entries are its own.
	 *
	 * @param array<RelationInterface> $relations
	 *
	 * @throws InvalidFormException
	 */
	private function assertBulkCreates(array $relations, ORMOptionsInterface $req): void
	{
		/** @var array<string, array{table: Table, field: string, forms: list<array<string, mixed>>}> $by_table */
		$by_table = [];

		foreach ($relations as $relation) {
			// A virtual relation's controller is the project's own: what it creates is not known to be
			// rows of one table.
			if (!$relation instanceof Relation) {
				continue;
			}

			$payload = $req->getFormField($relation->getName());

			if (empty($payload) || !\is_array($payload)) {
				continue;
			}

			$entries = $relation->isPaginated() ? $payload : [$payload];
			$target  = $relation->getTargetTable();
			$name    = $target->getFullName();

			foreach ($entries as $entry) {
				if (!\is_array($entry) || [] === $entry || !empty($entry[RESTFulAPIRequest::ATTACH_PARAM])) {
					continue;
				}

				unset($entry[RESTFulAPIRequest::DELETE_PARAM]);

				$by_table[$name] ??= ['table' => $target, 'field' => $relation->getName(), 'forms' => []];
				$by_table[$name]['forms'][] = ORM::formByFullNames($target, $entry);
			}
		}

		foreach ($by_table as $bulk) {
			if (\count($bulk['forms']) < 2) {
				continue;
			}

			RESTFulService::assertBulkSize(\count($bulk['forms']), $bulk['field']);

			ORM::ctrl($bulk['table'])->getCRUD()->assertCreateBulk($bulk['forms']);
		}
	}

	/**
	 * Resolve relations.
	 *
	 * @param array<int, string> $relations_names_list
	 *
	 * @throws BadRequestException|ForbiddenException
	 */
	private function resolveRelations(
		array $relations_names_list,
		bool $allow_paginated
	): array {
		$table       = $this->table;
		$missing     = [];
		$relations   = [];
		$v_relations = [];

		// we firstly check all relation
		foreach ($relations_names_list as $name) {
			$rel = null;

			if ($table->hasRelation($name)) {
				$rel = $relations[$name] = $table->getRelation($name);
			} elseif ($table->hasVirtualRelation($name)) {
				$rel = $v_relations[$name] = $table->getVirtualRelation($name);
			} else {
				$missing[] = $name;
			}

			if ($rel) {
				self::assertNotPrivateRelation($rel);

				if (!$allow_paginated && $rel->isPaginated()) {
					throw new BadRequestException(
						'OZ_RELATION_IS_PAGINATED_AND_SHOULD_BE_RETRIEVED_WITH_DEDICATED_ENDPOINT',
						['relation' => $name]
					);
				}
			}
		}

		// checks if there are missing relations
		if (\count($missing)) {
			throw new BadRequestException('OZ_RELATION_NOT_DEFINED', ['relations' => $missing]);
		}

		return [
			Relation::class        => $relations,
			VirtualRelation::class => $v_relations,
		];
	}

	/**
	 * Creates, patches or delete relations.
	 *
	 * @throws InvalidFormException
	 */
	private function processRelative(
		RelationInterface $relation,
		ORMEntity $entity,
		array $rel_entry,
		bool $patch
	): void {
		// The markers say what to do with the entry, and are not part of the row it names: gobl reads
		// what remains as the relative's columns.
		$delete = !empty($rel_entry[RESTFulAPIRequest::DELETE_PARAM]);
		$attach = !empty($rel_entry[RESTFulAPIRequest::ATTACH_PARAM]);

		unset($rel_entry[RESTFulAPIRequest::DELETE_PARAM], $rel_entry[RESTFulAPIRequest::ATTACH_PARAM]);

		if ($delete && $attach) {
			throw new InvalidFormException('OZ_RELATION_ENTRY_ATTACH_OR_DELETE', [
				'relation' => $relation->getName(),
			]);
		}

		try {
			$r_ctrl = $relation->getController();

			if ($attach) {
				// Linking an existing record, which a create picks as well as an update.
				$r_ctrl->attach($entity, $rel_entry);
			} elseif ($patch) {
				if ($delete) {
					$r_ctrl->delete($entity, $rel_entry);
				} else {
					$r_ctrl->update($entity, $rel_entry);
				}
			} else {
				$r_ctrl->create($entity, $rel_entry);
			}
		} catch (Throwable $t) {
			$data = [
				'relation' => $relation->getName(),
			];

			// What the relation refused is said as itself, with the field it names: a client shows
			// it on that field, where a generic failure says nothing it can act on.
			if ($t instanceof ORMQueryException && \str_starts_with($t->getMessage(), 'GOBL_ORM_RELATION_')) {
				throw new InvalidFormException($t->getMessage(), $data + $t->getData(), $t);
			}

			if ($t instanceof ORMQueryException) {
				$data['previous'] = [
					'error' => $t->getMessage(),
					'data'  => $t->getData(),
				];
			}

			throw new InvalidFormException('OZ_RELATION_PROCESSING_FAILED', $data, $t);
		}
	}
}
