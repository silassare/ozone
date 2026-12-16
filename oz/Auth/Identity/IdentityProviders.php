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

namespace OZONE\Core\Auth\Identity;

use OZONE\Core\App\Settings;
use OZONE\Core\Auth\Identity\Interfaces\IdentityProviderInterface;
use OZONE\Core\Exceptions\NotFoundException;
use OZONE\Core\Exceptions\RuntimeException;

/**
 * The identity providers a project offers, from `oz.auth.identity.providers`: a name to an entry
 * whose `provider` is a class implementing {@see IdentityProviderInterface}. None by default; an
 * entry set to `false` or `null` is off.
 */
final class IdentityProviders
{
	public const string SETTINGS = 'oz.auth.identity.providers';

	/** The member of an entry naming its class. */
	public const string CLASS_KEY = 'provider';

	/**
	 * The names of the providers offered.
	 *
	 * @return list<string>
	 */
	public static function names(): array
	{
		$names = [];

		foreach (Settings::load(self::SETTINGS) as $name => $entry) {
			if (\is_array($entry)) {
				$names[] = (string) $name;
			}
		}

		return $names;
	}

	/**
	 * A provider offered, by name.
	 *
	 * @throws NotFoundException when the project offers none of that name
	 */
	public static function get(string $name): IdentityProviderInterface
	{
		$entry = Settings::get(self::SETTINGS, $name);

		if (!\is_array($entry)) {
			throw new NotFoundException('OZ_IDENTITY_PROVIDER_UNKNOWN', ['provider' => $name]);
		}

		$class = $entry[self::CLASS_KEY] ?? null;

		if (!\is_string($class) || !\is_subclass_of($class, IdentityProviderInterface::class)) {
			throw new RuntimeException(\sprintf(
				'The identity provider "%s" must name in "%s" a class implementing %s.',
				$name,
				self::CLASS_KEY,
				IdentityProviderInterface::class
			))->suspectConfig(self::SETTINGS, $name);
		}

		/** @var array<string, mixed> $entry */
		return $class::fromConfig($name, $entry);
	}

	/**
	 * What a sign-in page offers: each provider's name and label.
	 *
	 * @return list<array{name: string, label: string}>
	 */
	public static function offered(): array
	{
		return \array_map(static function (string $name): array {
			$provider = self::get($name);

			return ['name' => $provider->getName(), 'label' => $provider->getLabel()];
		}, self::names());
	}
}
