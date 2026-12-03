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

namespace OZONE\Core\Plugins;

use InvalidArgumentException;
use JsonException;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Utils\ComposerJSON;

/**
 * Class PluginPackage.
 *
 * What a Composer package says about the plugin it ships. Its `composer.json` says only that it is
 * an OZone package, with `"extra": { "ozone": true }`, and an `ozone.json` beside it says the rest:
 *
 * ```json
 * {
 *     "$schema": "./vendor/silassare/ozone/schemas/ozone.schema.json",
 *     "plugin": "Vendor\\Package\\ThePlugin",
 *     "afterCreate": ["the-command", "the-action"]
 * }
 * ```
 *
 * `plugin` is the class `oz.plugins` enables. `afterCreate` is an `oz` command line run inside a
 * project once the plugin is enabled in it: the step that makes a project use what the package
 * ships. A key the format does not have is refused, as the schema refuses it. Read without loading
 * the package, since it is read in a process that installed the package after it started, or
 * outside any project.
 */
final readonly class PluginPackage
{
	/**
	 * The key of `extra` that marks an OZone package, set to `true`.
	 */
	public const string MARKER = 'ozone';

	/**
	 * The file beside `composer.json` that holds what the package declares.
	 */
	public const string FILE = 'ozone.json';

	/**
	 * The schema of {@see self::FILE}, relative to OZone's root.
	 */
	public const string SCHEMA = 'schemas/ozone.schema.json';

	/**
	 * The keys {@see self::FILE} may hold.
	 */
	public const array KEYS = ['$schema', 'plugin', 'afterCreate'];

	/**
	 * @param string       $name        the package's Composer name
	 * @param class-string $plugin      the plugin class to enable
	 * @param list<string> $afterCreate the `oz` arguments of its after-create step, empty for none
	 * @param list<string> $requires    the packages its `require` names
	 */
	private function __construct(
		public string $name,
		public string $plugin,
		public array $afterCreate,
		public array $requires,
	) {}

	/**
	 * Reads the package installed in `$dir`.
	 *
	 * @throws RuntimeException when it has no `composer.json`, is not marked as an OZone package, has
	 *                          no {@see self::FILE} beside the mark or one without the mark, or
	 *                          declares in a shape that is not the one above
	 */
	public static function fromDir(string $dir): self
	{
		$dir  = \rtrim($dir, '/\\') . \DIRECTORY_SEPARATOR;
		$file = $dir . 'composer.json';

		try {
			$composer = new ComposerJSON($file);
		} catch (InvalidArgumentException $e) {
			throw new RuntimeException(\sprintf('"%s" is not a readable composer.json.', $file), null, $e);
		}

		$name     = $composer->get('name');
		$label    = \is_string($name) ? $name : $file;
		$marked   = true === $composer->get('extra.' . self::MARKER);
		$declared = $dir . self::FILE;

		if (!$marked) {
			throw new RuntimeException(\is_file($declared) ? \sprintf(
				'The package "%s" ships an %s, but its composer.json does not say "extra": { "%s": true }.',
				$label,
				self::FILE,
				self::MARKER
			) : \sprintf(
				'The package "%s" is not an OZone package: its composer.json does not say "extra": { "%s": true }.',
				$label,
				self::MARKER
			));
		}

		$declaration = self::declaration($declared, $label);
		$requires    = \array_keys((array) $composer->get('require', []));

		/** @var class-string $plugin */
		$plugin = $declaration['plugin'];

		return new self($label, $plugin, $declaration['afterCreate'], \array_map('strval', $requires));
	}

	/**
	 * The packages in the order their steps run: a package after every listed package it requires,
	 * as their plugins boot ({@see Plugins::bootOrder()}), otherwise in the order given.
	 *
	 * @param list<self> $packages
	 *
	 * @return list<self>
	 *
	 * @throws RuntimeException on a cycle among them
	 */
	public static function order(array $packages): array
	{
		$by_name = [];

		foreach ($packages as $package) {
			$by_name[$package->name] = $package;
		}

		$order = [];
		$done  = [];

		foreach ($packages as $package) {
			self::visit($package, $by_name, $order, $done, []);
		}

		return $order;
	}

	/**
	 * What the package's {@see self::FILE} declares, checked against the format.
	 *
	 * @return array{plugin: string, afterCreate: list<string>}
	 *
	 * @throws RuntimeException naming the package and what is wrong
	 */
	private static function declaration(string $file, string $label): array
	{
		if (!\is_file($file)) {
			throw new RuntimeException(\sprintf(
				'The package "%s" says it is an OZone package, but ships no %s beside its composer.json.',
				$label,
				self::FILE
			));
		}

		try {
			$data = \json_decode((string) \file_get_contents($file), true, 512, \JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw new RuntimeException(\sprintf('The %s of "%s" is not JSON.', self::FILE, $label), null, $e);
		}

		$fail = static fn (string $what): RuntimeException => new RuntimeException(
			\sprintf('The %s of "%s" %s.', self::FILE, $label, $what)
		);

		if (!\is_array($data) || ([] !== $data && \array_is_list($data))) {
			throw $fail('is not an object');
		}

		$unknown = \array_diff(\array_map('strval', \array_keys($data)), self::KEYS);

		if ([] !== $unknown) {
			throw $fail(\sprintf('has keys the format does not have: %s', \implode(', ', $unknown)));
		}

		if (isset($data['$schema']) && !\is_string($data['$schema'])) {
			throw $fail('has a "$schema" that is not a string');
		}

		$plugin = $data['plugin'] ?? null;

		if (!\is_string($plugin) || '' === $plugin) {
			throw $fail('declares no plugin: it has no "plugin"');
		}

		$after = $data['afterCreate'] ?? [];
		$words = \is_array($after) && \array_is_list($after)
			&& [] === \array_filter($after, static fn ($v): bool => !\is_string($v) || '' === $v);

		if (!$words) {
			throw $fail('has an "afterCreate" that is not a list of words');
		}

		/** @var list<string> $after */
		return ['plugin' => $plugin, 'afterCreate' => $after];
	}

	/**
	 * @param array<string, self> $by_name
	 * @param list<self>          $order
	 * @param array<string, true> $done
	 * @param array<string, true> $visiting the packages being placed, for a cycle
	 */
	private static function visit(self $package, array $by_name, array &$order, array &$done, array $visiting): void
	{
		if (isset($done[$package->name])) {
			return;
		}

		if (isset($visiting[$package->name])) {
			throw new RuntimeException(\sprintf(
				'The packages %s require one another: no order runs their steps.',
				\implode(', ', \array_keys($visiting))
			));
		}

		$visiting[$package->name] = true;

		foreach ($package->requires as $required) {
			if (isset($by_name[$required])) {
				self::visit($by_name[$required], $by_name, $order, $done, $visiting);
			}
		}

		$done[$package->name] = true;
		$order[]              = $package;
	}
}
