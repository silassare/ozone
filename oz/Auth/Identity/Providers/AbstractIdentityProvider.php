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

namespace OZONE\Core\Auth\Identity\Providers;

use Override;
use OZONE\Core\Auth\Identity\IdentityHttp;
use OZONE\Core\Auth\Identity\IdentityProviders;
use OZONE\Core\Auth\Identity\Interfaces\IdentityProviderInterface;
use OZONE\Core\Exceptions\RuntimeException;

/**
 * What every provider reads of its entry in `oz.auth.identity.providers`: `client_id`, the
 * `client_secret` when it has one, `label`, and `scopes` in place of its own.
 */
abstract class AbstractIdentityProvider implements IdentityProviderInterface
{
	/**
	 * @param array<string, mixed> $config
	 */
	final public function __construct(protected readonly string $name, protected readonly array $config) {}

	#[Override]
	public static function fromConfig(string $name, array $config): static
	{
		return new static($name, $config);
	}

	#[Override]
	public function getName(): string
	{
		return $this->name;
	}

	#[Override]
	public function getLabel(): string
	{
		return $this->optional('label') ?? \ucfirst($this->name);
	}

	protected function clientId(): string
	{
		return $this->required('client_id');
	}

	protected function clientSecret(): ?string
	{
		return $this->optional('client_secret');
	}

	/**
	 * The scopes asked for: the entry's `scopes`, else the provider's own.
	 *
	 * @param list<string> $default
	 *
	 * @return list<string>
	 */
	protected function scopes(array $default): array
	{
		$scopes = $this->config['scopes'] ?? null;

		return \is_array($scopes) && [] !== $scopes
			? \array_values(\array_map(\strval(...), \array_filter($scopes, \is_string(...))))
			: $default;
	}

	protected function http(): IdentityHttp
	{
		return IdentityHttp::fromSettings();
	}

	/**
	 * A member of the entry that must be a text, refused naming the provider when it is not.
	 */
	protected function required(string $key): string
	{
		return $this->optional($key) ?? throw new RuntimeException(\sprintf(
			'The identity provider "%s" has no "%s" in %s.',
			$this->name,
			$key,
			IdentityProviders::SETTINGS
		))->suspectConfig(IdentityProviders::SETTINGS, $this->name);
	}

	protected function optional(string $key): ?string
	{
		$value = $this->config[$key] ?? null;

		return \is_string($value) && '' !== $value ? $value : null;
	}
}
