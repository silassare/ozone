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

namespace OZONE\Core\Columns;

use Gobl\DBAL\Column;
use Gobl\DBAL\Types\TypeString;
use OZONE\Core\Crypt\Password;
use OZONE\Core\Exceptions\RuntimeException;
use SensitiveParameter;

/**
 * A column holding what identifies a person, and what replaces it in a copy made anonymous.
 *
 * The mark is the column's meta under {@see self::META}: one of the cases' values, or, for a fixed
 * replacement, `['fixed' => <value>]`. It is read from the schema alone, so a project marks its own
 * columns the way OZone marks its own:
 *
 * ```php
 * $tb->string('nickname')->setMetaKey(PersonalData::META, PersonalData::NAME->value);
 * $tb->string('notes')->setMetaKey(PersonalData::META, ['fixed' => '']);
 * ```
 *
 * A replacement is made from the value it replaces under a key of the copy's own (an HMAC): the
 * same value gets the same replacement wherever it is, so a unique column stays unique and a value
 * repeated in another table (a username and the row naming it) still matches, while nothing of the
 * original can be read back from it without that key, which is never kept.
 */
enum PersonalData: string
{
	/** The meta key a personal column is marked under. */
	public const string META = 'personal';

	/** The domain every replacement address is at: reserved for examples (RFC 2606), never delivered. */
	public const string EMAIL_DOMAIN = 'example.com';

	/** An email address: replaced by an address at {@see self::EMAIL_DOMAIN}. */
	case EMAIL = 'email';

	/** A phone number: replaced by digits of the same count, behind the same leading `+` when it has one. */
	case PHONE = 'phone';

	/** A name: replaced by `name_` and letters and digits, which every name and username column accepts. */
	case NAME = 'name';

	/**
	 * An email address or a phone number, whichever the value is (a message's destination):
	 * replaced as {@see self::EMAIL} when it holds an `@`, as {@see self::PHONE} otherwise (a
	 * device's identifier included, which then becomes digits).
	 */
	case CONTACT = 'contact';

	/**
	 * A date, as a Unix time or as text: replaced by another day of the same year, in the same
	 * form, so an age stays about right and a date column keeps its range.
	 */
	case DATE = 'date';

	/**
	 * A password hash: replaced by the hash of a password nobody knows, the same for every row of
	 * one copy, so a user of the copy signs in through a password reset.
	 */
	case SECRET = 'secret';

	/** A value replaced by the one the mark gives. */
	case FIXED = 'fixed';

	/**
	 * The mark a column carries, and for {@see self::FIXED} the value it gives, or null for a column
	 * that is not personal.
	 *
	 * @return null|array{0: self, 1: mixed}
	 *
	 * @throws RuntimeException naming a column whose mark is not one of these
	 */
	public static function of(Column $column): ?array
	{
		// On the column, or on its type: a column a table builder makes from a type (`string()`,
		// `int()`) is marked through the type, whose meta the column takes only once its table is
		// locked, and a schema read before that still has it on the type alone.
		$mark = $column->getMeta()->get(self::META) ?? $column->getType()->getMeta()->get(self::META);

		if (null === $mark) {
			return null;
		}

		if (\is_array($mark) && \array_key_exists(self::FIXED->value, $mark)) {
			return [self::FIXED, $mark[self::FIXED->value]];
		}

		$kind = \is_string($mark) ? self::tryFrom($mark) : null;

		if (null === $kind || self::FIXED === $kind) {
			throw new RuntimeException(\sprintf(
				'The column "%s" is marked "%s" personal: give one of "email", "phone", "name",'
					. ' or ["fixed" => <value>].',
				$column->getFullName(),
				\is_string($mark) ? $mark : \get_debug_type($mark)
			));
		}

		return [$kind, null];
	}

	/**
	 * What replaces a value of a column marked this way.
	 *
	 * Null and the empty string are kept: an absent value identifies no one, and replacing it would
	 * make an optional column look filled in.
	 *
	 * @param string $key   the copy's own key, random and never kept
	 * @param mixed  $fixed the value a {@see self::FIXED} mark gives
	 * @param int    $max   the most characters the column takes, 0 for no limit
	 */
	public function replace(mixed $value, #[SensitiveParameter] string $key, mixed $fixed = null, int $max = 0): mixed
	{
		if (self::FIXED === $this) {
			return $fixed;
		}

		if (null === $value || '' === $value) {
			return $value;
		}

		$value = (string) $value;
		$hash  = \hash_hmac('sha256', $this->value . "\0" . $value, $key);

		$out = match ($this) {
			self::EMAIL   => self::emailOf($hash),
			self::NAME    => 'name_' . \substr($hash, 0, 12),
			self::PHONE   => self::phoneOf($value, $hash),
			self::CONTACT => \str_contains($value, '@') ? self::emailOf($hash) : self::phoneOf($value, $hash),
			self::DATE    => self::dateOf($value, $hash),
			self::SECRET  => self::secretOf($key),
		};

		return $max > 0 && \strlen($out) > $max ? \substr($out, 0, $max) : $out;
	}

	/**
	 * The most characters a column takes, from its string type, 0 when it says none.
	 */
	public static function maxOf(Column $column): int
	{
		$type = $column->getType()->getBaseType();

		return $type instanceof TypeString ? (int) $type->getOption('max', 0) : 0;
	}

	private static function emailOf(string $hash): string
	{
		return 'user_' . \substr($hash, 0, 16) . '@' . self::EMAIL_DOMAIN;
	}

	/**
	 * Another day of the value's year, in the value's form: a Unix time stays one, a text date is
	 * written `Y-m-d`, or `Y-m-d H:i:s` when it carried a time. A value that reads as no date is
	 * replaced by the first day of 1970, in its form.
	 */
	private static function dateOf(string $value, string $hash): string
	{
		$unix = \ctype_digit(\ltrim($value, '-'));
		$time = $unix ? (int) $value : \strtotime($value);
		$time = false === $time ? 0 : $time;
		$year = (int) \gmdate('Y', $time);
		// Never the day it was: moved from it by 1 to 364 days, around the year.
		$day  = ((int) \gmdate('z', $time) + 1 + \hexdec(\substr($hash, 0, 8)) % 364) % 365;
		$new  = \gmmktime(0, 0, 0, 1, 1 + $day, $year);

		if ($unix) {
			return (string) $new;
		}

		return \gmdate(\strlen($value) > 10 ? 'Y-m-d H:i:s' : 'Y-m-d', $new);
	}

	/**
	 * The hash of a random password, made once per copy: a hash is slow on purpose, and one per
	 * row would make a copy of many users take minutes.
	 */
	private static function secretOf(#[SensitiveParameter] string $key): string
	{
		/** @var array<string, string> $made */
		static $made = [];

		$id = \hash('sha256', $key);

		return $made[$id] ??= Password::hash(\bin2hex(\random_bytes(32)));
	}

	/**
	 * Digits as many as the number had, none of them its own: the hash read as digits, the first
	 * never a zero, so the number keeps its length and its shape (a `+` stays a `+`).
	 */
	private static function phoneOf(string $value, string $hash): string
	{
		$plus   = \str_starts_with($value, '+');
		$count  = \max(6, \strlen((string) \preg_replace('~\D~', '', $value)));
		$digits = '';

		for ($i = 0; \strlen($digits) < $count; ++$i) {
			$digits .= (string) \hexdec(\substr(\hash('sha256', $hash . $i), 0, 12));
		}

		$digits = \substr($digits, 0, $count);
		$digits = '0' === $digits[0] ? '1' . \substr($digits, 1) : $digits;

		return ($plus ? '+' : '') . $digits;
	}
}
