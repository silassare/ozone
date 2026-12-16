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

namespace OZONE\Core\Utils;

use DateTimeImmutable;
use DateTimeZone;
use OZONE\Core\App\Settings;
use OZONE\Core\Exceptions\RuntimeException;
use Throwable;

/**
 * Lightweight immutable date/time helper.
 */
final class DateTimeUtils
{
	private DateTimeImmutable $dt;

	private function __construct(DateTimeImmutable $dt)
	{
		$this->dt = $dt;
	}

	/**
	 * Return a DateTimeUtils representing the current moment.
	 */
	public static function now(DateTimeZone|string|null $timezone = null): static
	{
		return new self(new DateTimeImmutable('now', self::resolveTimezone($timezone)));
	}

	/**
	 * A timestamp, read in a time zone (UTC when none is given).
	 */
	public static function at(int $timestamp, DateTimeZone|string|null $timezone = null): static
	{
		return new self(new DateTimeImmutable('@' . $timestamp)->setTimezone(self::resolveTimezone($timezone)));
	}

	/**
	 * The same day at a time of day ("H:i"), in the same time zone.
	 */
	public function atTime(string $time): static
	{
		return new self(new DateTimeImmutable($this->dt->format('Y-m-d') . ' ' . $time, $this->dt->getTimezone()));
	}

	/**
	 * Parse a date/time string into a DateTimeUtils instance.
	 */
	public static function parse(string $time, DateTimeZone|string|null $timezone = null): static
	{
		$tz = self::resolveTimezone($timezone);
		$dt = new DateTimeImmutable($time, $tz);

		return new self($dt);
	}

	/**
	 * Get the day of the month (1-31).
	 */
	public function getDay(): int
	{
		return (int) $this->dt->format('j');
	}

	/**
	 * Return a new instance pointing to the last day of the current month.
	 */
	public function endOfMonth(): static
	{
		// 't' returns number of days in the current month
		$lastDay = (int) $this->dt->format('t');

		return new self($this->dt->setDate(
			(int) $this->dt->format('Y'),
			(int) $this->dt->format('n'),
			$lastDay
		)->setTime(23, 59, 59));
	}

	/**
	 * Return a new instance one day in the future.
	 */
	public function addDay(): static
	{
		return new self($this->dt->modify('+1 day'));
	}

	/**
	 * Return a new instance one day in the past.
	 */
	public function subDay(): static
	{
		return new self($this->dt->modify('-1 day'));
	}

	/**
	 * Check whether this instance is strictly before another.
	 *
	 * @param static $other
	 */
	public function lessThan(self $other): bool
	{
		return $this->dt < $other->dt;
	}

	/**
	 * Check whether this instance is strictly after another.
	 *
	 * @param static $other
	 */
	public function greaterThan(self $other): bool
	{
		return $this->dt > $other->dt;
	}

	/**
	 * Check whether this instance falls within [$start, $end] (inclusive).
	 *
	 * @param static $start
	 * @param static $end
	 */
	public function between(self $start, self $end): bool
	{
		return $this->dt >= $start->dt && $this->dt <= $end->dt;
	}

	/**
	 * The project's time zone (`OZ_PROJECT_TIME_ZONE`): the local time of what the server writes for
	 * people to read, and of a cron schedule that names none.
	 *
	 * @throws RuntimeException when the setting names no time zone
	 */
	public static function projectTimeZone(): DateTimeZone
	{
		$name = Settings::get('oz.config', 'OZ_PROJECT_TIME_ZONE');

		try {
			return new DateTimeZone(\is_string($name) && '' !== $name ? $name : 'UTC');
		} catch (Throwable $t) {
			throw new RuntimeException(\sprintf('The setting "OZ_PROJECT_TIME_ZONE" names no time zone: %s', \var_export($name, true)), null, $t);
		}
	}

	/**
	 * Resolve a timezone argument to a DateTimeZone instance.
	 */
	private static function resolveTimezone(DateTimeZone|string|null $timezone): DateTimeZone
	{
		if ($timezone instanceof DateTimeZone) {
			return $timezone;
		}

		if (\is_string($timezone)) {
			return new DateTimeZone($timezone);
		}

		return new DateTimeZone('UTC');
	}
}
