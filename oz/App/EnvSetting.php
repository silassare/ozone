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

namespace OZONE\Core\App;

/**
 * Class EnvSetting.
 *
 * A setting read from an environment variable, written in a settings file as
 * `env_setting('APP_ORIGIN', 'http://localhost')`.
 *
 * **Kept as written.** A settings file that called `env()` held the value it read, and the next
 * `Settings::set()` of another key of the group wrote that value back as a literal: the variable
 * was read once and never again. This is the variable itself, resolved when the group is read
 * ({@see Settings::load()}) and written back as the same call when the group is written, so a
 * deployment and a developer's machine read one file with their own values.
 */
final readonly class EnvSetting
{
	/**
	 * @param string                     $name    the environment variable
	 * @param null|bool|float|int|string $default what is read where the variable is not set
	 */
	public function __construct(
		public string $name,
		public null|bool|float|int|string $default = null,
	) {}

	/**
	 * Restores one from what `var_export()` wrote of it: what a compiled settings bundle holds.
	 *
	 * @param array<string, mixed> $state
	 */
	public static function __set_state(array $state): self
	{
		$default = $state['default'] ?? null;

		return new self(
			(string) ($state['name'] ?? ''),
			null === $default || \is_scalar($default) ? $default : null,
		);
	}

	/**
	 * The value read now.
	 */
	public function value(): null|bool|float|int|string
	{
		return env($this->name, $this->default);
	}

	/**
	 * A value with every setting read from the environment in it read now, arrays walked.
	 */
	public static function resolve(mixed $value): mixed
	{
		if ($value instanceof self) {
			return $value->value();
		}

		if (\is_array($value)) {
			return \array_map(self::resolve(...), $value);
		}

		return $value;
	}

	/**
	 * The call a settings file writes it as.
	 */
	public function export(): string
	{
		return \sprintf('env_setting(%s, %s)', \var_export($this->name, true), \var_export($this->default, true));
	}
}
