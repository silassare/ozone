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

namespace OZONE\Tests\Plugins;

use Opis\JsonSchema\Validator;
use Override;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Plugins\PluginPackage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a package says of the plugin it ships, read from the ozone.json its composer.json points to,
 * the format read the way its schema reads it, and the order its after-create step runs in among
 * others.
 *
 * @internal
 */
#[CoversClass(PluginPackage::class)]
final class PluginPackageTest extends TestCase
{
	/** @var list<string> */
	private array $dirs = [];

	#[Override]
	protected function tearDown(): void
	{
		foreach ($this->dirs as $dir) {
			foreach (['composer.json', PluginPackage::FILE] as $file) {
				if (\is_file($dir . '/' . $file)) {
					\unlink($dir . '/' . $file);
				}
			}

			\rmdir($dir);
		}

		$this->dirs = [];

		parent::tearDown();
	}

	public function testReadsThePluginItsStepAndWhatItRequires(): void
	{
		$package = PluginPackage::fromDir($this->package(
			'acme/shop',
			['plugin' => 'Acme\\Shop\\ShopPlugin', 'afterCreate' => ['shop', 'init']],
			['php' => '>=8.5', 'acme/base' => '^1.0']
		));

		self::assertSame('acme/shop', $package->name);
		self::assertSame('Acme\\Shop\\ShopPlugin', $package->plugin);
		self::assertSame(['shop', 'init'], $package->afterCreate);
		self::assertSame(['php', 'acme/base'], $package->requires);
	}

	public function testAPackageWithNoStepHasNone(): void
	{
		$package = PluginPackage::fromDir($this->package('acme/base', ['plugin' => 'Acme\\Base\\BasePlugin']));

		self::assertSame([], $package->afterCreate);
	}

	public function testRefusesAPackageThatIsNotMarked(): void
	{
		$dir = $this->package('acme/plain', null, marked: false);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('The package "acme/plain" is not an OZone package');

		PluginPackage::fromDir($dir);
	}

	public function testRefusesAMarkWithNoFile(): void
	{
		$dir = $this->package('acme/half', null);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('says it is an OZone package, but ships no ozone.json');

		PluginPackage::fromDir($dir);
	}

	public function testRefusesAFileWithNoMark(): void
	{
		$dir = $this->package('acme/unmarked', ['plugin' => 'Acme\\Unmarked\\Plugin'], marked: false);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('ships an ozone.json, but its composer.json does not say');

		PluginPackage::fromDir($dir);
	}

	public function testRefusesAFileThatIsNotJson(): void
	{
		$dir = $this->package('acme/broken', null);

		\file_put_contents($dir . '/' . PluginPackage::FILE, '{ "plugin": ');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('The ozone.json of "acme/broken" is not JSON.');

		PluginPackage::fromDir($dir);
	}

	public function testRefusesAKeyTheFormatDoesNotHave(): void
	{
		$dir = $this->package('acme/extra', ['plugin' => 'Acme\\Extra\\Plugin', 'after-create' => ['x']]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('has keys the format does not have: after-create');

		PluginPackage::fromDir($dir);
	}

	public function testRefusesAStepThatIsNotAListOfWords(): void
	{
		$dir = $this->package('acme/odd', ['plugin' => 'Acme\\Odd\\OddPlugin', 'afterCreate' => 'odd init']);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('has an "afterCreate" that is not a list of words');

		PluginPackage::fromDir($dir);
	}

	/**
	 * The reader and the schema answer the same for every document: the format is spelled twice, once
	 * for a project at run time and once for an editor, and this is what keeps the two one format.
	 */
	#[DataProvider('provideDocuments')]
	public function testTheReaderAndTheSchemaAgree(string $json, bool $valid): void
	{
		$schema = \dirname(__DIR__, 2) . '/' . PluginPackage::SCHEMA;
		$result = (new Validator())->validate(
			\json_decode($json, false, 512, \JSON_THROW_ON_ERROR),
			(string) \file_get_contents($schema)
		);

		self::assertSame($valid, $result->isValid(), 'The schema says otherwise of ' . $json);

		$dir = $this->package('acme/doc', null);

		\file_put_contents($dir . '/' . PluginPackage::FILE, $json);

		try {
			PluginPackage::fromDir($dir);
			$read = true;
		} catch (RuntimeException) {
			$read = false;
		}

		self::assertSame($valid, $read, 'The reader says otherwise of ' . $json);
	}

	/**
	 * @return iterable<string, array{string, bool}>
	 */
	public static function provideDocuments(): iterable
	{
		yield 'the fixture package' => [
			(string) \file_get_contents(\dirname(__DIR__) . '/Integration/Cli/fixtures/after-create-plugin/ozone.json'),
			true,
		];

		yield 'a plugin alone' => ['{"plugin": "A\\\\P"}', true];

		yield 'an empty step' => ['{"plugin": "A\\\\P", "afterCreate": []}', true];

		yield 'a schema line' => ['{"$schema": "x.json", "plugin": "A\\\\P"}', true];

		yield 'no plugin' => ['{"afterCreate": ["a"]}', false];

		yield 'an empty plugin' => ['{"plugin": ""}', false];

		yield 'a plugin that is not a string' => ['{"plugin": 1}', false];

		yield 'a step as one string' => ['{"plugin": "A\\\\P", "afterCreate": "a b"}', false];

		yield 'an empty word' => ['{"plugin": "A\\\\P", "afterCreate": ["a", ""]}', false];

		yield 'a word that is not a string' => ['{"plugin": "A\\\\P", "afterCreate": ["a", 2]}', false];

		yield 'a step as an object' => ['{"plugin": "A\\\\P", "afterCreate": {"a": "b"}}', false];

		yield 'an unknown key' => ['{"plugin": "A\\\\P", "settings": {}}', false];

		yield 'a schema line that is not a string' => ['{"$schema": 1, "plugin": "A\\\\P"}', false];

		yield 'a list' => ['["A\\\\P"]', false];

		yield 'a string' => ['"A\\\\P"', false];
	}

	public function testOrdersAPackageAfterTheListedOnesItRequires(): void
	{
		$shop = PluginPackage::fromDir($this->package('acme/shop', ['plugin' => 'Acme\\Shop\\ShopPlugin'], ['acme/base' => '*']));
		$base = PluginPackage::fromDir($this->package('acme/base', ['plugin' => 'Acme\\Base\\BasePlugin'], ['psr/log' => '*']));
		$blog = PluginPackage::fromDir($this->package('acme/blog', ['plugin' => 'Acme\\Blog\\BlogPlugin']));

		self::assertSame(
			['acme/base', 'acme/shop', 'acme/blog'],
			\array_map(static fn (PluginPackage $p): string => $p->name, PluginPackage::order([$shop, $base, $blog]))
		);
	}

	public function testRefusesPackagesThatRequireOneAnother(): void
	{
		$one = PluginPackage::fromDir($this->package('acme/one', ['plugin' => 'Acme\\One\\OnePlugin'], ['acme/two' => '*']));
		$two = PluginPackage::fromDir($this->package('acme/two', ['plugin' => 'Acme\\Two\\TwoPlugin'], ['acme/one' => '*']));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('require one another');

		PluginPackage::order([$one, $two]);
	}

	/**
	 * A package's directory holding its composer.json, marked as an OZone package unless `$marked` is
	 * false, and the ozone.json `$declaration` when one is given.
	 *
	 * @param null|array<string, mixed> $declaration
	 * @param array<string, string>     $require
	 */
	private function package(string $name, ?array $declaration, array $require = [], bool $marked = true): string
	{
		$dir      = \sys_get_temp_dir() . '/oz-plugin-package-' . \str_replace('/', '-', $name) . '-' . \uniqid();
		$composer = ['name' => $name];

		if ([] !== $require) {
			$composer['require'] = $require;
		}

		if ($marked) {
			$composer['extra'] = [PluginPackage::MARKER => true];
		}

		\mkdir($dir);
		\file_put_contents($dir . '/composer.json', \json_encode($composer, \JSON_THROW_ON_ERROR));

		if (null !== $declaration) {
			\file_put_contents($dir . '/' . PluginPackage::FILE, \json_encode($declaration, \JSON_THROW_ON_ERROR));
		}

		$this->dirs[] = $dir;

		return $dir;
	}
}
