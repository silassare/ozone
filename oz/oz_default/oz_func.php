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

use Gobl\DBAL\Interfaces\RDBMSInterface;
use OZONE\Core\App\Context;
use OZONE\Core\App\Db;
use OZONE\Core\App\EnvSetting;
use OZONE\Core\App\Interfaces\AppInterface;
use OZONE\Core\Auth\AuthUsers;
use OZONE\Core\Auth\Interfaces\AuthenticationMethodInterface;
use OZONE\Core\Auth\Interfaces\AuthUserInterface;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Logger\Logger;
use OZONE\Core\OZone;
use OZONE\Core\Scopes\Interfaces\ScopeInterface;
use Psr\Log\LogLevel;

if (!\function_exists('oz_logger')) {
	/**
	 * Get the logger instance or log a value.
	 */
	function oz_logger(mixed $value = null): Logger
	{
		static $logger = null;

		if (null === $logger) {
			$logger = new Logger();
		}

		if (null !== $value) {
			$level = $value instanceof Throwable ? LogLevel::ERROR : LogLevel::DEBUG;
			$logger->log($level, $value);
		}

		return $logger;
	}

	/**
	 * Write a stack trace to log file.
	 *
	 * This is useful for debugging and prevent possible throwable silencing
	 * that may occur in upper catch blocks and lead to unexpected behavior.
	 *
	 * This is one of the most common mistakes:
	 *
	 * ```
	 * try {
	 *    functionWithImportantLogicThatMayThrow();
	 * } catch (Throwable) {
	 *   // the error is silenced here
	 * }
	 *
	 * // to solve this problem, you can use oz_trace like this:
	 * function functionWithImportantLogicThatMayThrow(): void {
	 *   try {
	 *    // some code
	 *  } catch (Throwable $t) {
	 *   oz_trace('functionWithImportantLogicThatMayThrow failed', ['data' => 'some data'], $t);
	 *   throw $t; // rethrow the error that can be silenced in upper catch blocks
	 * }
	 *```
	 *
	 * @param string         $message  The error message
	 * @param null|array     $data     The error data
	 * @param null|Throwable $previous The previous exception
	 */
	function oz_trace(string $message, ?array $data = [], ?Throwable $previous = null): void
	{
		try {
			throw new RuntimeException($message, $data, $previous);
		} catch (RuntimeException $e) {
			oz_logger()->debug($e);
		}
	}

	/**
	 * Alias for {@see OZone::app()}.
	 */
	function app(): AppInterface
	{
		return OZone::app();
	}

	/**
	 * Get the value of an environment variable.
	 *
	 * Answers whether or not an app is running: a settings file reads this, and reading one is not
	 * always something an app does ({@see OZone::env()}).
	 *
	 * @param null|bool|float|int|string $default
	 */
	function env(string $key, mixed $default = null): bool|float|int|string|null
	{
		return OZone::env()->get($key, $default);
	}

	/**
	 * A setting read from an environment variable, which a settings file keeps as written: read
	 * when its group is read, written back as this call when the group is ({@see EnvSetting}).
	 */
	function env_setting(string $name, null|bool|float|int|string $default = null): EnvSetting
	{
		return new EnvSetting($name, $default);
	}

	/**
	 * Alias for {@see Db::get()}.
	 */
	function db(): RDBMSInterface
	{
		return Db::get();
	}

	/**
	 * Alias for {@see Context::current()}.
	 */
	function context(): Context
	{
		return Context::current();
	}

	/**
	 * Alias for {@see Context::auth()}.
	 *
	 * @param null|Context $ctx instance of {@see Context} to use or null to use the current one
	 */
	function auth(?Context $ctx = null): AuthenticationMethodInterface
	{
		$ctx ??= context();

		return $ctx->auth();
	}

	/**
	 * Get the current authenticated user.
	 *
	 * @param null|Context $ctx instance of {@see Context} to use or null to use the current one
	 */
	function user(?Context $ctx = null): AuthUserInterface
	{
		return auth($ctx)->user();
	}

	/**
	 * Alias for {@see Context::getAuthUsers()}.
	 *
	 * @param null|Context $ctx instance of {@see Context} to use or null to use the current one
	 */
	function authUsers(?Context $ctx = null): AuthUsers
	{
		$ctx ??= context();

		return $ctx->getAuthUsers();
	}

	/**
	 * Alias for {@see AppInterface::getScope()}.
	 *
	 * @param null|string $scope the scope name to use or null to use the current one
	 */
	function scope(?string $scope = null): ScopeInterface
	{
		return app()->getScope($scope);
	}
}
