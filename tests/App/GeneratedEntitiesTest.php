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

namespace OZONE\Tests\App;

use Gobl\DBAL\Table;
use Gobl\ORM\ORMController;
use Gobl\ORM\ORMEntity;
use Gobl\ORM\ORMTableQuery;
use Gobl\ORM\Utils\ORMClassKind;
use OZONE\Core\App\Db;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use PropertyHookType;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Class GeneratedEntitiesTest.
 *
 * OZone's own entity classes, as the suite's sandbox generated them (the same generation `oz db
 * build` runs). `make lint` analyses them, which catches a generator writing code that does not
 * hold together, never one writing the wrong code: a column with no property, a property of the
 * wrong type, a relation with no getter.
 *
 * Two checks, deliberately apart. One is read from the schema and from nothing the generator wrote:
 * every column, every relation and every class kind is there. The other is a committed surface of
 * every entity -- each property's read and write types and each public method's signature -- so a
 * change in what is generated, from the schema or from the generator, has to be deliberate.
 *
 * @internal
 */
#[CoversClass(Db::class)]
final class GeneratedEntitiesTest extends TestCase
{
	private const string NAMESPACE = 'OZONE\Core\Db';

	public function testEveryColumnRelationAndClassOfTheSchemaIsGenerated(): void
	{
		$tables = self::tables();

		self::assertNotEmpty($tables);

		foreach ($tables as $table) {
			$name = $table->getName();

			foreach (ORMClassKind::cases() as $kind) {
				self::assertTrue(
					\class_exists($kind->getClassFQN($table, true)),
					\sprintf('%s: no %s class %s', $name, $kind->value, $kind->getClassFQN($table, true))
				);
			}

			$entity = ORMClassKind::ENTITY->getClassFQN($table, true);
			$base   = ORMClassKind::BASE_ENTITY->getClassFQN($table, true);

			self::assertTrue(\is_subclass_of($entity, $base), $name . ': the entity extends its base');
			self::assertTrue(\is_subclass_of($base, ORMEntity::class), $name . ': the base is an ORM entity');
			self::assertTrue(
				\is_subclass_of(ORMClassKind::QUERY->getClassFQN($table, true), ORMTableQuery::class),
				$name . ': the query is a table query'
			);
			self::assertTrue(
				\is_subclass_of(ORMClassKind::CONTROLLER->getClassFQN($table, true), ORMController::class),
				$name . ': the controller is an ORM controller'
			);

			$class = new ReflectionClass($entity);

			self::assertSame($name, $class->getConstant('TABLE_NAME'));
			self::assertSame(self::NAMESPACE, $class->getConstant('TABLE_NAMESPACE'));

			foreach ($table->getColumns() as $column) {
				$short = $column->getName();
				$where = \sprintf('%s.%s', $name, $short);

				self::assertSame(
					$column->getFullName(),
					$class->getConstant('COL_' . \strtoupper($short)),
					$where . ': its COL_ constant names the column'
				);
				self::assertTrue($class->hasProperty($short), $where . ': no property');

				$property = $class->getProperty($short);
				$type     = $property->getType();

				self::assertTrue($property->isPublic(), $where . ': the property is public');
				self::assertNotNull($property->getHook(PropertyHookType::Get), $where . ': no get hook');
				self::assertNotNull($property->getHook(PropertyHookType::Set), $where . ': no set hook');
				self::assertNotNull($type, $where . ': the property is untyped');
				// An auto-incremented key has no value until the row is saved.
				self::assertSame(
					$column->getType()->isNullable() || $column->getType()->isAutoIncremented(),
					$type->allowsNull(),
					$where . ': the property is nullable exactly when the column is, or is auto-incremented'
				);
			}

			foreach ([...$table->getRelations(), ...$table->getVirtualRelations()] as $relation) {
				self::assertTrue(
					$class->hasMethod($relation->getGetterName()),
					\sprintf('%s: no %s() for the relation "%s"', $name, $relation->getGetterName(), $relation->getName())
				);
			}
		}
	}

	public function testTheEntitiesAreTheOnesRecorded(): void
	{
		$fixture  = __DIR__ . \DIRECTORY_SEPARATOR . 'fixtures' . \DIRECTORY_SEPARATOR . 'entities.surface';
		$actual   = self::surface();
		$recorded = \is_file($fixture) ? (string) \file_get_contents($fixture) : null;
		$same     = null !== $recorded && \trim($recorded) === \trim($actual);

		if (!$same) {
			// Written where it can be compared, and copied over the fixture when the change is meant.
			$written = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'oz_entities_' . \getmypid() . '.surface';

			\file_put_contents($written, $actual);

			self::fail(\sprintf(
				"%s\nCompare: diff %s %s\nCopy it over the fixture when the change is meant.",
				null === $recorded
					? 'The recorded surface is missing.'
					: 'The generated entities are no longer the ones recorded.',
				$fixture,
				$written
			));
		}

		self::assertTrue($same);
	}

	/**
	 * OZone's own tables, by name.
	 *
	 * @return list<Table>
	 */
	private static function tables(): array
	{
		$tables = \array_values(db()->getTables(self::NAMESPACE));

		\usort($tables, static fn (Table $a, Table $b): int => \strcmp($a->getName(), $b->getName()));

		return $tables;
	}

	/**
	 * Every entity as text: its constants, each property's read and write types, and each public
	 * method its base class declares, with its signature. In declaration order, which is the
	 * schema's.
	 */
	private static function surface(): string
	{
		$lines = [];

		foreach (self::tables() as $table) {
			$base = new ReflectionClass(ORMClassKind::BASE_ENTITY->getClassFQN($table, true));

			$lines[] = \sprintf('%s %s', $table->getName(), ORMClassKind::ENTITY->getClassFQN($table, true));

			foreach ($base->getReflectionConstants() as $constant) {
				if ($constant->getDeclaringClass()->getName() === $base->getName()) {
					$lines[] = \sprintf('  const %s = %s', $constant->getName(), \var_export($constant->getValue(), true));
				}
			}

			foreach ($base->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
				if ($property->getDeclaringClass()->getName() !== $base->getName()) {
					continue;
				}

				$set   = $property->getHook(PropertyHookType::Set);
				$value = null === $set ? null : ($set->getParameters()[0] ?? null);
				$write = null === $value ? '-' : (string) ($value->getType() ?? 'mixed');

				$lines[] = \sprintf('  prop %s: %s <- %s', $property->getName(), (string) $property->getType(), $write);
			}

			foreach ($base->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
				if ($method->getDeclaringClass()->getName() !== $base->getName()) {
					continue;
				}

				$lines[] = '  ' . self::signature($method);
			}
		}

		return \implode("\n", $lines) . "\n";
	}

	private static function signature(ReflectionMethod $method): string
	{
		$params = [];

		foreach ($method->getParameters() as $param) {
			$type     = $param->getType();
			$params[] = \trim(
				(null === $type ? '' : (string) $type) . ' '
					. ($param->isVariadic() ? '...' : '') . '$' . $param->getName()
					. ($param->isDefaultValueAvailable() ? ' = ' . self::export($param->getDefaultValue()) : '')
			);
		}

		$return = $method->getReturnType();

		return \sprintf(
			'%s%s(%s)%s',
			$method->isStatic() ? 'static ' : '',
			$method->getName(),
			\implode(', ', $params),
			null === $return ? '' : ': ' . $return
		);
	}

	/**
	 * A default value on one line.
	 */
	private static function export(mixed $value): string
	{
		return match (true) {
			\is_object($value) => $value::class,
			\is_array($value)  => (string) \json_encode($value, \JSON_UNESCAPED_SLASHES),
			default            => \var_export($value, true),
		};
	}
}
