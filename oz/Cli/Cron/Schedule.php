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

namespace OZONE\Core\Cli\Cron;

use Closure;
use DateTime;
use DateTimeZone;
use Exception;
use Override;
use OZONE\Core\Utils\DateTimeUtils;
use Stringable;

/**
 * Class Schedule.
 */
final class Schedule implements Stringable
{
	public const int SUNDAY = 0;

	public const int MONDAY = 1;

	public const int TUESDAY = 2;

	public const int WEDNESDAY = 3;

	public const int THURSDAY = 4;

	public const int FRIDAY = 5;

	public const int SATURDAY = 6;

	private string $minute;

	private string $hour;

	private string $dayOfMonth;

	private string $month;

	private string $dayOfWeek;

	/** The time zone it is evaluated in; the project's where none is set. */
	private DateTimeZone|string|null $timezone = null;

	/** @var array<callable(int):bool> */
	private array $only_if = [];

	/**
	 * Scheduler constructor.
	 *
	 * @param string $expression the Cron expression representing the task's frequency
	 */
	public function __construct(string $expression = '* * * * *')
	{
		$segments = \preg_split('/\s+/', $expression);

		$this->minute     = $segments[0] ?? '*';
		$this->hour       = $segments[1] ?? '*';
		$this->dayOfMonth = $segments[2] ?? '*';
		$this->month      = $segments[3] ?? '*';
		$this->dayOfWeek  = $segments[4] ?? '*';
	}

	#[Override]
	public function __toString()
	{
		return \implode(' ', [$this->minute, $this->hour, $this->dayOfMonth, $this->month, $this->dayOfWeek]);
	}

	/**
	 * Checks if the task is due to run based on the cron expression, read on the clock of the
	 * schedule's time zone ({@see self::timezone()}, the project's where none is set): `0 8 * * *`
	 * is 08:00 there.
	 *
	 * Where the clock changes, a time is run once: an hour the clock repeats runs on its first pass
	 * only, and a time the clock skips runs at the first minute after the change.
	 *
	 * @param int $time the timestamp to check against
	 *
	 * @throws Exception
	 */
	public function isDue(int $time): bool
	{
		$zone = $this->zone();
		$cron = new CronExpression((string) $this);
		$now  = self::clockAt($time, $zone);

		// The second pass of an hour the clock repeats: its times ran on the first.
		if (self::clockAt($time - 3600, $zone)->format('Y-m-d H:i') === $now->format('Y-m-d H:i')) {
			return false;
		}

		if ($cron->isDue($now)) {
			return true;
		}

		// The first minute after the clock jumped forward: the times it skipped run now. The
		// expression reads only the clock's fields, so a skipped time is read on a zone without one.
		$before  = self::clockAt($time - 60, $zone);
		$skipped = \intdiv($now->getOffset() - $before->getOffset(), 60);

		if ($skipped > 0) {
			$wall = new DateTime($before->format('Y-m-d H:i'), new DateTimeZone('UTC'));

			for ($i = 1; $i <= $skipped; ++$i) {
				if ($cron->isDue($wall->modify('+1 minute'))) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Checks if all conditions are met for the current schedule, at a time: now when none is given.
	 * Each condition is handed that time ({@see self::when()}).
	 *
	 * @param null|int $time the timestamp the conditions are read at
	 */
	public function shouldRun(?int $time = null): bool
	{
		$time ??= \time();

		foreach ($this->only_if as $fn) {
			if ($fn($time)) {
				continue;
			}

			return false;
		}

		return true;
	}

	/**
	 * Returns next run time.
	 *
	 * @param int $time_from the timestamp to calculate the next run time from
	 *
	 * @throws Exception
	 */
	public function getNextRunTime(int $time_from): int
	{
		$zone = $this->zone();
		$cron = new CronExpression((string) $this);
		$from = $time_from;

		// The expression's next time on the clock, unless the clock skips a time it names before it
		// (run at the first minute after the jump, as isDue() runs it) or it is the second pass of
		// an hour the clock repeats (not run: the search goes on from it). A repeated hour is passed
		// twice at most, so a few rounds always end.
		for ($round = 0; $round < 4; ++$round) {
			$next = $cron->getNextRunDate(self::clockAt($from, $zone))->getTimestamp();

			// The first entry is the state at the start, not a change.
			foreach (\array_slice($zone->getTransitions($from + 1, $next) ?: [], 1) as $transition) {
				$at = $transition['ts'];

				if ($at > $from && $at < $next && $this->isDue($at)) {
					return $at;
				}
			}

			if ($this->isDue($next)) {
				return $next;
			}

			$from = $next;
		}

		return $from;
	}

	/**
	 * Schedule the task to run between start and end time.
	 *
	 * @param string $startTime the start time in "H:i" format
	 * @param string $endTime   the end time in "H:i" format
	 */
	public function between(string $startTime, string $endTime): static
	{
		return $this->when($this->inTimeInterval($startTime, $endTime));
	}

	/**
	 * Schedule the task to not run between start and end time.
	 *
	 * @param string $startTime the start time in "H:i" format
	 * @param string $endTime   the end time in "H:i" format
	 */
	public function notBetween(string $startTime, string $endTime): static
	{
		$predicate = $this->inTimeInterval($startTime, $endTime);

		return $this->when(static fn (int $time): bool => !$predicate($time));
	}

	/**
	 * Schedule the task to run every minute.
	 */
	public function everyMinute(): static
	{
		return $this->setPosition(1, '*');
	}

	/**
	 * Schedule the task to run every two minutes.
	 */
	public function everyTwoMinutes(): static
	{
		return $this->setPosition(1, '*/2');
	}

	/**
	 * Schedule the task to run every three minutes.
	 */
	public function everyThreeMinutes(): static
	{
		return $this->setPosition(1, '*/3');
	}

	/**
	 * Schedule the task to run every four minutes.
	 */
	public function everyFourMinutes(): static
	{
		return $this->setPosition(1, '*/4');
	}

	/**
	 * Schedule the task to run every five minutes.
	 */
	public function everyFiveMinutes(): static
	{
		return $this->setPosition(1, '*/5');
	}

	/**
	 * Schedule the task to run every ten minutes.
	 */
	public function everyTenMinutes(): static
	{
		return $this->setPosition(1, '*/10');
	}

	/**
	 * Schedule the task to run every fifteen minutes.
	 */
	public function everyFifteenMinutes(): static
	{
		return $this->setPosition(1, '*/15');
	}

	/**
	 * Schedule the task to run every thirty minutes.
	 *
	 * @param bool $atMinuteZeroAndThirty if true, run at minutes 0 and 30 of each hour; otherwise every
	 *                                    30 minutes from minute 0
	 */
	public function everyThirtyMinutes(bool $atMinuteZeroAndThirty = false): static
	{
		return $this->setPosition(1, $atMinuteZeroAndThirty ? '0,30' : '*/30');
	}

	/**
	 * Schedule the task to run hourly.
	 */
	public function everyHour(): static
	{
		return $this->setPosition(1, 0);
	}

	/**
	 * Schedule the task to run hourly at a given offset in the hour.
	 *
	 * @param int|int[] $offset the minute(s) of the hour to run at (0-59)
	 */
	public function everyHourAt(array|int $offset): static
	{
		return $this->setPosition(1, \is_array($offset) ? \implode(',', $offset) : $offset);
	}

	/**
	 * Schedule the task to run every odd hour.
	 */
	public function everyOddHour(): static
	{
		return $this->setPosition(1, 0)
			->setPosition(2, '1-23/2');
	}

	/**
	 * Schedule the task to run every two hours.
	 */
	public function everyTwoHours(): static
	{
		return $this->setPosition(1, 0)
			->setPosition(2, '*/2');
	}

	/**
	 * Schedule the task to run every three hours.
	 */
	public function everyThreeHours(): static
	{
		return $this->setPosition(1, 0)
			->setPosition(2, '*/3');
	}

	/**
	 * Schedule the task to run every four hours.
	 */
	public function everyFourHours(): static
	{
		return $this->setPosition(1, 0)
			->setPosition(2, '*/4');
	}

	/**
	 * Schedule the task to run every six hours.
	 */
	public function everySixHours(): static
	{
		return $this->setPosition(1, 0)
			->setPosition(2, '*/6');
	}

	/**
	 * Schedule the task to run daily.
	 */
	public function daily(): static
	{
		return $this->setPosition(1, 0)
			->setPosition(2, 0);
	}

	/**
	 * Schedule the task at a given time.
	 */
	public function at(string $time): static
	{
		return $this->dailyAt($time);
	}

	/**
	 * Schedule the task to run daily at a given time (10:00, 19:30, etc).
	 *
	 * @param string $time the time in "H:i" format
	 */
	public function dailyAt(string $time): static
	{
		$segments = \explode(':', $time);

		return $this->setPosition(2, (int) $segments[0])
			->setPosition(1, 2 === \count($segments) ? (int) $segments[1] : '0');
	}

	/**
	 * Schedule the task to run twice daily.
	 *
	 * @param int $first  the hour of the first run (0-23)
	 * @param int $second the hour of the second run (0-23)
	 */
	public function twiceDaily(int $first = 1, int $second = 13): static
	{
		return $this->twiceDailyAt($first, $second);
	}

	/**
	 * Schedule the task to run twice daily at a given offset.
	 *
	 * @param int $first  the hour of the first run (0-23)
	 * @param int $second the hour of the second run (0-23)
	 * @param int $offset the minute of the hour to run at (0-59)
	 */
	public function twiceDailyAt(int $first = 1, int $second = 13, int $offset = 0): static
	{
		$hours = $first . ',' . $second;

		return $this->setPosition(1, $offset)
			->setPosition(2, $hours);
	}

	/**
	 * Schedule the task to run only on weekdays.
	 */
	public function weekdays(): static
	{
		return $this->days(self::MONDAY . '-' . self::FRIDAY);
	}

	/**
	 * Schedule the task to run only on weekends.
	 */
	public function weekends(): static
	{
		return $this->days(self::SATURDAY . ',' . self::SUNDAY);
	}

	/**
	 * Schedule the task to run only on Mondays.
	 */
	public function mondays(): static
	{
		return $this->days(self::MONDAY);
	}

	/**
	 * Schedule the task to run only on Tuesdays.
	 */
	public function tuesdays(): static
	{
		return $this->days(self::TUESDAY);
	}

	/**
	 * Schedule the task to run only on Wednesdays.
	 */
	public function wednesdays(): static
	{
		return $this->days(self::WEDNESDAY);
	}

	/**
	 * Schedule the task to run only on Thursdays.
	 */
	public function thursdays(): static
	{
		return $this->days(self::THURSDAY);
	}

	/**
	 * Schedule the task to run only on Fridays.
	 */
	public function fridays(): static
	{
		return $this->days(self::FRIDAY);
	}

	/**
	 * Schedule the task to run only on Saturdays.
	 */
	public function saturdays(): static
	{
		return $this->days(self::SATURDAY);
	}

	/**
	 * Schedule the task to run only on Sundays.
	 */
	public function sundays(): static
	{
		return $this->days(self::SUNDAY);
	}

	/**
	 * Schedule the task to run weekly.
	 */
	public function weekly(): static
	{
		return $this->setPosition(1, 0)
			->setPosition(2, 0)
			->setPosition(5, 0);
	}

	/**
	 * Schedule the task to run weekly on a given day and time.
	 *
	 * @param int|int[]|string $dayOfWeek the day(s) of the week (0-6, 0 is Sunday): an int constant, a
	 *                                    list of them, or a cron field string (e.g. '1-5')
	 * @param string           $time      the time in "H:i" format
	 */
	public function weeklyOn(mixed $dayOfWeek, string $time = '0:0'): static
	{
		$this->dailyAt($time);

		return $this->days($dayOfWeek);
	}

	/**
	 * Schedule the task to run monthly.
	 */
	public function monthly(): static
	{
		return $this->setPosition(1, 0)
			->setPosition(2, 0)
			->setPosition(3, 1);
	}

	/**
	 * Schedule the task to run monthly on a given day and time.
	 *
	 * @param int    $dayOfMonth the day of the month to run on (1-31)
	 * @param string $time       the time in "H:i" format
	 */
	public function monthlyOn(int $dayOfMonth = 1, string $time = '0:0'): static
	{
		$this->dailyAt($time);

		return $this->setPosition(3, $dayOfMonth);
	}

	/**
	 * Schedule the task to run twice monthly at a given time.
	 *
	 * @param int    $first  the day of the month for the first run (1-31)
	 * @param int    $second the day of the month for the second run (1-31)
	 * @param string $time   the time in "H:i" format
	 */
	public function twiceMonthly(int $first = 1, int $second = 16, string $time = '0:0'): static
	{
		$daysOfMonth = $first . ',' . $second;

		$this->dailyAt($time);

		return $this->setPosition(3, $daysOfMonth);
	}

	/**
	 * Schedule the task to run on the last day of the month.
	 *
	 * The day-of-month field is set to `28-31` (all potential last days) and a
	 * lazy predicate is added so the task only fires when today's date equals
	 * the actual last day of the current month.
	 *
	 * @param string $time the time in "H:i" format
	 */
	public function lastDayOfMonth(string $time = '0:0'): static
	{
		$this->dailyAt($time);

		$this->setPosition(3, '28-31');

		return $this->when(function (int $time): bool {
			$now = DateTimeUtils::at($time, $this->zone());

			return $now->getDay() === $now->endOfMonth()->getDay();
		});
	}

	/**
	 * Schedule the task to run quarterly.
	 */
	public function quarterly(): static
	{
		return $this->setPosition(1, 0)
			->setPosition(2, 0)
			->setPosition(3, 1)
			->setPosition(4, '1-12/3');
	}

	/**
	 * Schedule the task to run quarterly on a given day and time.
	 *
	 * @param int|string $dayOfQuarter the day of the quarter to run on (1-31)
	 * @param string     $time         the time in "H:i" format
	 */
	public function quarterlyOn(int|string $dayOfQuarter = 1, string $time = '0:0'): static
	{
		$this->dailyAt($time);

		return $this->setPosition(3, $dayOfQuarter)
			->setPosition(4, '1-12/3');
	}

	/**
	 * Schedule the task to run yearly.
	 */
	public function yearly(): static
	{
		return $this->setPosition(1, 0)
			->setPosition(2, 0)
			->setPosition(3, 1)
			->setPosition(4, 1);
	}

	/**
	 * Schedule the task to run yearly on a given month, day, and time.
	 *
	 * @param int|string $month      the month to run on (1-12)
	 * @param int|string $dayOfMonth the day of the month to run on (1-31)
	 * @param string     $time       the time in "H:i" format
	 */
	public function yearlyOn(int|string $month = 1, int|string $dayOfMonth = 1, string $time = '0:0'): static
	{
		$this->dailyAt($time);

		return $this->setPosition(3, $dayOfMonth)
			->setPosition(4, $month);
	}

	/**
	 * Set the days of the week the task should run on.
	 *
	 * @param int|int[]|string $days the day(s) of the week (0-6, 0 is Sunday): an int constant, a list of
	 *                               them, a cron field string (e.g. '1-5'), or several ints as separate arguments
	 */
	public function days(mixed $days): static
	{
		$days = \is_array($days) ? $days : \func_get_args();

		return $this->setPosition(5, \implode(',', $days));
	}

	/**
	 * Set the timezone the date should be evaluated on.
	 *
	 * @param DateTimeZone|string $timezone the timezone to set (e.g., "UTC", "America/New_York", etc.)
	 */
	public function timezone(DateTimeZone|string $timezone): static
	{
		$this->timezone = $timezone;

		return $this;
	}

	/**
	 * Skip this execution if the task is more than `$grace_minutes` late.
	 *
	 * Useful for tasks that should not run if the cron daemon was offline and
	 * the scheduled window has already passed. The check is evaluated lazily at
	 * {@link shouldRun()} time.
	 *
	 * @param int $grace_minutes how many minutes past the scheduled time are acceptable (>= 1)
	 */
	public function skipIfLate(int $grace_minutes = 5): static
	{
		return $this->when(function (int $time) use ($grace_minutes): bool {
			$now = $time;

			// Approximate the most recent due time by searching one full
			// day backward in one-minute steps until we find a slot that
			// isDue(). We look in 60-second windows for up to 1440 minutes.
			$prev_due = null;

			for ($offset = 1; $offset <= 1440; ++$offset) {
				$candidate = $now - ($offset * 60);

				if ($this->isDue($candidate)) {
					$prev_due = $candidate;

					break;
				}
			}

			if (null === $prev_due) {
				return true; // no previous slot found - let it run
			}

			return ($now - $prev_due) <= ($grace_minutes * 60);
		});
	}

	/**
	 * Run only when the given callable returns true.
	 *
	 * The callable is evaluated lazily at {@link shouldRun()} time, not at schedule
	 * build time, and handed the timestamp it is read at; one that takes no argument ignores it.
	 * Chain multiple calls to AND them together.
	 *
	 * @param callable(int):bool $fn predicate that returns true when the task should run
	 */
	public function when(callable $fn): static
	{
		$this->only_if[] = $fn;

		return $this;
	}

	/**
	 * The time zone the schedule is read in: its own, or the project's.
	 */
	private function zone(): DateTimeZone
	{
		$zone = $this->timezone ?? DateTimeUtils::projectTimeZone();

		return $zone instanceof DateTimeZone ? $zone : new DateTimeZone($zone);
	}

	/**
	 * A timestamp on the clock of a time zone.
	 */
	private static function clockAt(int $time, DateTimeZone $zone): DateTime
	{
		return new DateTime('@' . $time)->setTimezone($zone);
	}

	/**
	 * Returns a closure that checks whether a time falls in the given interval.
	 *
	 * The closure is evaluated lazily: $now, $start, and $end are resolved each time
	 * it is called (i.e. at shouldRun() time, from the time shouldRun() is given), not at
	 * schedule-build time, and on that time's day in the schedule's time zone.
	 *
	 * When $endTime < $startTime the interval wraps across midnight: $start is moved
	 * back one day (if $start > $now) or $end is moved forward one day.
	 *
	 * @param string $startTime the start time in "H:i" format
	 * @param string $endTime   the end time in "H:i" format
	 *
	 * @return Closure(int):bool
	 */
	private function inTimeInterval(string $startTime, string $endTime): Closure
	{
		return function (int $time) use ($startTime, $endTime): bool {
			$zone  = $this->zone();
			$now   = DateTimeUtils::at($time, $zone);
			$start = $now->atTime($startTime);
			$end   = $now->atTime($endTime);

			if ($end->lessThan($start)) {
				if ($start->greaterThan($now)) {
					$start = $start->subDay();
				} else {
					$end = $end->addDay();
				}
			}

			return $now->between($start, $end);
		};
	}

	/**
	 * Set the position of the given value.
	 *
	 * @param int        $position 1: minute, 2: hour, 3: day of month, 4: month, 5: day of week
	 * @param int|string $value    the value to set at the given position
	 */
	private function setPosition(int $position, int|string $value): static
	{
		$str = (string) $value;

		if (1 === $position) {
			$this->minute = $str;
		} elseif (2 === $position) {
			$this->hour = $str;
		} elseif (3 === $position) {
			$this->dayOfMonth = $str;
		} elseif (4 === $position) {
			$this->month = $str;
		} elseif (5 === $position) {
			$this->dayOfWeek = $str;
		}

		return $this;
	}
}
