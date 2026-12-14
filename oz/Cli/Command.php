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

namespace OZONE\Core\Cli;

use Kli\KliAction;
use Kli\KliArgs;
use Kli\KliCommand;
use Override;
use OZONE\Core\Cli\Server\Interfaces\HostInterface;
use OZONE\Core\Cli\Server\LocalHost;
use OZONE\Core\Cli\Server\SshHost;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\OZone;

/**
 * Class Command.
 */
abstract class Command extends KliCommand
{
	/**
	 * Command constructor.
	 *
	 * @param string $name command name
	 * @param Cli    $cli  cli object to use
	 */
	protected function __construct(string $name, Cli $cli)
	{
		parent::__construct($name, $cli);
		$this->describe();
	}

	/**
	 * Should return a new instance.
	 */
	public static function instance(string $name, Cli $cli): static
	{
		return new static($name, $cli);
	}

	/**
	 * The OZone command line, with its JSON mode ({@see Cli::writeJson()}).
	 */
	#[Override]
	public function getCli(): Cli
	{
		$cli = parent::getCli();

		if (!$cli instanceof Cli) {
			throw new RuntimeException('An OZone command runs in the OZone command line.');
		}

		return $cli;
	}

	/**
	 * Adds a `--json` option to the action, which will make it output a JSON object instead of human-readable text.
	 */
	protected static function withJsonSupport(KliAction $action): void
	{
		$action->option('json', 'j')
			->description('Output the result as one JSON object, for tools.')
			->bool()
			->def(false);
	}

	/**
	 * Adds `--json` and `--json-stream` to the action: the second streams the action's events as
	 * JSON lines while it runs ({@see Cli::writeJsonEvent()}), then answers as `--json` does, on one line.
	 */
	protected static function withJsonStreamSupport(KliAction $action): void
	{
		self::withJsonSupport($action);

		$action->option(Cli::JSON_STREAM_OPTION)
			->description('Stream the events as JSON lines while it runs, then the result on one line, for tools.')
			->bool()
			->def(false);
	}

	/**
	 * Adds the options choosing the host an action acts on: this machine, or a server over SSH.
	 */
	protected static function withHostOptions(KliAction $action): void
	{
		$action->option('host')
			->description('Act on a server over SSH, user@host[:port], instead of this machine.')
			->string()
			->def('');
		$action->option('identity')
			->description('The private key for --host; by default the SSH agent and client configuration.')
			->string()
			->def('');
	}

	/**
	 * The host chosen by {@see withHostOptions()}.
	 */
	protected static function hostFromArgs(KliArgs $args): HostInterface
	{
		$target = (string) $args->get('host');

		if ('' === $target) {
			return new LocalHost();
		}

		$identity = (string) $args->get('identity');

		return SshHost::fromTarget($target, '' === $identity ? null : $identity);
	}

	/**
	 * Adds a `--scope` option to the action: what it reads, it reads as that scope of the project
	 * has it -- its routes, its settings -- and as the root scope where none is named.
	 */
	protected static function withScopeOption(KliAction $action): void
	{
		$action->option('scope', 's')
			->description('The scope to read, as its settings and routes make it; the root scope by default.')
			->string()
			->def('');
	}

	/**
	 * Runs `$fn` in the scope chosen by {@see withScopeOption()}, or where the command already is.
	 *
	 * @template T
	 *
	 * @param callable():T $fn
	 *
	 * @return T
	 */
	protected static function inScopeFromArgs(KliArgs $args, callable $fn): mixed
	{
		$name = (string) $args->get('scope');

		return '' === $name ? $fn() : OZone::inScope(app()->getScope($name), $fn);
	}

	/**
	 * Describe your command.
	 *
	 * Is called once the cli start.
	 * You can add Actions and Options to your command here.
	 */
	abstract protected function describe();
}
