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

namespace OZONE\Tests\Columns;

use Gobl\DBAL\Types\Type;
use OZONE\Core\App\Settings;
use OZONE\Core\Auth\AuthUsersRepository;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Class ColumnTypesSchemaTest.
 *
 * Holds `schemas/column-types.schema.json`, the published description of the options of OZone's
 * column types, to the type classes, so the two cannot drift apart:
 *
 * - a definition for every type `oz.db.columns.types` registers, and none for a type it does not;
 * - each definition lists exactly the options its class reads in `configure()`, read from the class
 *   itself, so an option added to one is missing from the other and fails here;
 * - every option the file lists is taken by the class: configured with a value the file allows, the
 *   type keeps it.
 *
 * @internal
 */
#[CoversNothing]
final class ColumnTypesSchemaTest extends TestCase
{
	private const string FILE = __DIR__ . '/../../schemas/column-types.schema.json';

	public function testEveryRegisteredTypeIsDescribedAndNoOther(): void
	{
		self::assertSame(\array_keys(self::registered()), \array_keys(self::described()));
	}

	public function testEachDefinitionListsTheOptionsItsClassReads(): void
	{
		$described = self::described();

		foreach (self::registered() as $name => $class) {
			$source = (string) \file_get_contents((string) new ReflectionClass($class)->getFileName());

			\preg_match_all('~\$options\[\'([a-z_:]+)\'\]~', $source, $m);

			$read = \array_values(\array_unique($m[1]));
			$listed = \array_values(\array_diff(\array_keys($described[$name]), ['type']));

			\sort($read);
			\sort($listed);

			self::assertSame($read, $listed, \sprintf('the options of "%s" (%s)', $name, $class));
		}
	}

	public function testEveryOptionListedIsKeptByItsType(): void
	{
		foreach (self::described() as $name => $properties) {
			$class   = self::registered()[$name];
			$options = [];

			foreach ($properties as $option => $schema) {
				if ('type' !== $option) {
					$options[$option] = self::sample($option, $schema);
				}
			}

			$kept = $class::getInstance($options)->toArray();

			self::assertSame($name, $kept['type']);

			foreach ($options as $option => $value) {
				self::assertArrayHasKey($option, $kept, \sprintf('"%s" does not keep "%s"', $name, $option));
				self::assertEquals($value, $kept[$option], \sprintf('"%s" changed "%s"', $name, $option));
			}
		}
	}

	/**
	 * The types `oz.db.columns.types` registers, by name.
	 *
	 * @return array<string, class-string<Type>>
	 */
	private static function registered(): array
	{
		/** @var array<string, class-string<Type>> $types */
		$types = Settings::load('oz.db.columns.types');

		\ksort($types);

		return $types;
	}

	/**
	 * The options the file describes, by type name.
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private static function described(): array
	{
		$schema = \json_decode((string) \file_get_contents(self::FILE), true, 512, \JSON_THROW_ON_ERROR);
		$types  = [];

		self::assertIsArray($schema);

		foreach ($schema['definitions'] as $definition) {
			$types[(string) $definition['properties']['type']['const']] = $definition['properties'];
		}

		\ksort($types);

		return $types;
	}

	/**
	 * A value the file allows for an option: its first example where it gives one, since a list of
	 * colors or a date is not something a sample made from the JSON type alone can be.
	 *
	 * @param array<string, mixed> $schema
	 */
	private static function sample(string $option, array $schema): mixed
	{
		if (\is_array($schema['examples'] ?? null) && \array_key_exists(0, $schema['examples'])) {
			return $schema['examples'][0];
		}

		return match ($schema['type'] ?? null) {
			'boolean' => true,
			'integer' => \max(1, (int) ($schema['minimum'] ?? 1)),
			'array'   => ['example.com'],
			default   => 'registered_as' === $option ? AuthUsersRepository::defaultType() : 'x',
		};
	}
}
