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

namespace OZONE\Core\Logger;

use JsonSerializable;
use Override;
use OZONE\Core\App\Settings;
use OZONE\Core\Exceptions\BaseException;
use OZONE\Core\Logger\Interfaces\LogWriterInterface;
use Throwable;

/**
 * Class LogWriter.
 */
class LogWriter implements LogWriterInterface
{
	protected readonly string $log_file;
	protected readonly int $max_size;
	protected readonly int $max_files;

	/**
	 * Whether no app was running, so the log file is a temporary fallback.
	 */
	protected readonly bool $fallback;

	/**
	 * LogWriter constructor.
	 *
	 * By default logs go to `ozone.{scope}.log` in the scope's logs dir (`.ozone/logs/`),
	 * rotated per `OZ_LOG_MAX_FILE_SIZE` and `OZ_LOG_MAX_FILES`.
	 *
	 * @param null|string $file      the log file
	 * @param null|int    $max_size  size, in bytes, beyond which the file is rotated
	 * @param null|int    $max_files how many rotated files are kept
	 */
	public function __construct(?string $file = null, ?int $max_size = null, ?int $max_files = null)
	{
		$fallback = false;

		if (null === $file) {
			try {
				$file = scope()->getLogsDir()->resolve('ozone.' . OZ_SCOPE_NAME . '.log');
			} catch (Throwable) {
				// No app yet (early boot, or the CLI outside a project). Never the working
				// directory: it can be a public one.
				$file     = \sys_get_temp_dir() . DS . 'ozone.log';
				$fallback = true;
			}
		}

		$this->log_file  = $file;
		$this->fallback  = $fallback;
		$this->max_size  = $max_size ?? (int) Settings::get('oz.logs', 'OZ_LOG_MAX_FILE_SIZE');
		$this->max_files = $max_files ?? (int) Settings::get('oz.logs', 'OZ_LOG_MAX_FILES', 5);
	}

	#[Override]
	public static function instance(): static
	{
		/** @var null|self $writer */
		static $writer;

		/** @var bool $building */
		static $building = false;

		// A fallback writer is replaced once an app is running.
		if ((null === $writer || $writer->fallback) && !$building) {
			// The constructor asks the scope for its logs directory and reads `oz.logs` twice, so
			// it can reach code that logs -- which asks for this writer, which was still null. What
			// a re-entrant call gets is the writer being built, or a fallback on the first turn.
			$building = true;

			try {
				$writer = new self();
			} finally {
				$building = false;
			}
		}

		return $writer ??= new self(\sys_get_temp_dir() . DS . 'ozone.log');
	}

	#[Override]
	public function write($level, mixed $message, array $context = []): void
	{
		$message = self::describe($message);
		$context = !empty($context) ? self::describe($context) : '';

		$date  = \date('Y-m-d H:i:s');
		$level = \strtoupper($level);

		$message = <<<LOG
			================================================================================
			[{$level}] {$date}
			================================================================================
			{$message}

			LOG;
		if (!empty($context)) {
			$message .= <<<LOG
				===
				{$context}

				LOG;
		}

		\clearstatcache(true, $this->log_file);

		$is_new = !\file_exists($this->log_file);

		if (!$is_new && \filesize($this->log_file) > $this->max_size) {
			try {
				$this->rotate();
				$is_new = true;
			} catch (Throwable) {
				// Another process may be rotating the same file: keep appending.
			}
		}

		if ($fp = \fopen($this->log_file, 'ab')) {
			\fwrite($fp, $message);
			\fclose($fp);

			if ($is_new) {
				\chmod($this->log_file, 0o660);
			}
		}
	}

	/**
	 * Moves the current file to `name.1.log`, shifting older ones (`name.1.log` to
	 * `name.2.log`, ...) and dropping the one beyond `max_files`.
	 */
	protected function rotate(): void
	{
		// Oldest first, so no file is overwritten before it has moved on.
		for ($i = $this->max_files; $i > 1; --$i) {
			$older = $this->rotatedFile($i - 1);

			if (\file_exists($older)) {
				\rename($older, $this->rotatedFile($i));
			}
		}

		if ($this->max_files > 0) {
			\rename($this->log_file, $this->rotatedFile(1));
		} else {
			\unlink($this->log_file);
		}
	}

	/**
	 * The path of the rotated file at the given index: `ozone.root.log` -> `ozone.root.1.log`,
	 * keeping the `.log` extension for ignore rules and log viewers.
	 */
	protected function rotatedFile(int $index): string
	{
		return (string) \preg_replace('~(\.log)?$~', '.' . $index . '$1', $this->log_file, 1);
	}

	/** How deep a logged array is described: what lies further is said as `[...]`. */
	protected const int DESCRIBE_DEPTH = 6;

	/**
	 * Returns a string representation of a value to be logged.
	 *
	 * An array is described entry by entry, never through `var_export()`: a context names an
	 * exception, whose trace holds the arguments of every call down to it -- the request, the app --
	 * and exporting that graph wrote tens of thousands of lines per entry, warned of each circular
	 * reference it met (each warning logged in turn), and held a request for most of a minute. An
	 * exception is its text, which names its trace without the arguments; any other object, its
	 * type, or its JSON where it says how it is written.
	 */
	protected static function describe(mixed $value, int $depth = 0): string
	{
		$prev_sep = "\n========previous========\n";

		if (null === $value) {
			$log = 'null';
		} elseif (\is_bool($value)) {
			$log = $value ? 'true' : 'false';
		} elseif (\is_scalar($value)) {
			$log = (string) $value;
		} elseif (\is_array($value)) {
			$log = self::describeArray($value, $depth);
		} elseif ($value instanceof Throwable) {
			$e   = $value;
			$log = BaseException::throwableToString($e);

			while ($e = $e->getPrevious()) {
				$log .= $prev_sep . BaseException::throwableToString($e);
			}
		} elseif ($value instanceof JsonSerializable) {
			/** @noinspection JsonEncodingApiUsageInspection */
			$log = \json_encode($value, \JSON_PRETTY_PRINT);
		} else {
			$log = \get_debug_type($value);
		}

		return \str_replace(['\n', '\t', '\/'], ["\n", "\t", '/'], $log);
	}

	/**
	 * An array as `key => value` lines, each value described as {@see self::describe()} describes
	 * it, nested arrays indented, and nothing below {@see self::DESCRIBE_DEPTH}.
	 *
	 * @param array<mixed> $value
	 */
	protected static function describeArray(array $value, int $depth): string
	{
		if ([] === $value) {
			return '[]';
		}

		if ($depth >= self::DESCRIBE_DEPTH) {
			return '[...]';
		}

		$indent = \str_repeat('  ', $depth + 1);
		$lines  = [];

		foreach ($value as $key => $item) {
			$said    = self::describe($item, $depth + 1);
			$lines[] = $indent . $key . ' => ' . \str_replace("\n", "\n" . $indent, $said);
		}

		return "[\n" . \implode("\n", $lines) . "\n" . \str_repeat('  ', $depth) . ']';
	}
}
