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

namespace OZONE\Core\Cli\Cmd;

use InvalidArgumentException;
use Kli\KliArgs;
use Kli\Table\KliTable;
use Override;
use OZONE\Core\Cli\Command;
use OZONE\Core\Cli\Server\Enums\PackageManager;
use OZONE\Core\Cli\Server\HostFacts;
use OZONE\Core\Cli\Server\Interfaces\HostInterface;
use OZONE\Core\Cli\Server\Provisioner;
use OZONE\Core\Cli\Server\ProvisionManifest;
use OZONE\Core\Cli\Server\ProvisionPlan;
use OZONE\Core\Cli\Server\ProvisionStep;
use OZONE\Core\Cli\Server\SshHost;
use OZONE\Core\Cli\Utils\Utils;

/**
 * Class ServerCmd.
 *
 * Prepares a server that will not run Docker (or installs Docker on one that will).
 *
 * This is deliberately not in the `install` script: here it is versioned with the framework, it can
 * be printed before it runs, it reads the extensions the project actually requires, and it records
 * what it did so a second run is a diff.
 */
final class ServerCmd extends Command
{
	/**
	 * Provisions this host.
	 */
	public function provision(KliArgs $args): void
	{
		$cli     = $this->getCli();
		$dry_run = (bool) $args->get('dry-run');
		$yes     = (bool) $args->get('yes');
		$host    = self::hostFromArgs($args);
		// A user other than root provisions through sudo, where it asks no password.
		$host    = $host instanceof SshHost ? $host->asRoot() ?? $host : $host;
		$manager = PackageManager::detect($host);

		$provisioner = new Provisioner(
			$manager,
			(string) $args->get('mode'),
			(string) $args->get('web-server'),
			(string) $args->get('db'),
			(bool) $args->get('redis'),
			(int) $args->get('ssh-port'),
			Utils::parseList((string) $args->get('domains')),
			(string) $args->get('tls-email'),
			!$args->get('no-firewall'),
			self::nodeMajor($args->get('node')),
			!$args->get('no-db-admin'),
			'' === (string) $args->get('tls-dns') ? null : (string) $args->get('tls-dns'),
			\array_map(\strtolower(...), Utils::parseList((string) $args->get('tls-http'))),
		);

		$plan     = $provisioner->plan();
		$manifest = ProvisionManifest::load((string) $args->get('manifest'), $host);

		if ($plan->isEmpty()) {
			$cli->info('Nothing to do.');

			return;
		}

		$this->showPlan($plan, $manifest, $host, $manager);

		if ($dry_run) {
			$cli->info('Nothing was run (--dry-run).');

			return;
		}

		if (!$host->isRoot()) {
			$cli->error(\sprintf(
				'Provisioning needs root on %s: sign in as root, or as a user whose sudo asks no password.'
					. ' Use --dry-run to see the plan.',
				$host->describe()
			));

			return;
		}

		if (!$yes) {
			if (!$cli->canPrompt()) {
				$cli->error('Refusing to provision without confirmation: pass --yes, or run --dry-run first.');

				return;
			}

			$answer = \strtolower(\trim($cli->readLine('Run this plan? [y/N] ')));

			if ('y' !== $answer && 'yes' !== $answer) {
				$cli->info('Cancelled.');

				return;
			}
		}

		// The DNS provider's token, read from a file and never from an argument, written on the host
		// for certbot before anything runs.
		$dns = (string) $args->get('tls-dns');

		if ('' !== $dns) {
			$token_file = (string) $args->get('tls-dns-token-file');
			$token      = '' === $token_file ? false : @\file_get_contents($token_file);

			if (false === $token) {
				$cli->error('--tls-dns needs the file holding the provider\'s API token (--tls-dns-token-file).');

				return;
			}

			$path = Provisioner::dnsCredentialsPath($dns);

			if (!$host->writeSecret($path, Provisioner::dnsCredentials($dns, $token))) {
				$cli->error(\sprintf('Could not write %s on %s.', $path, $host->describe()));

				return;
			}
		}

		$ran = $plan->run($host, $manifest, static function (ProvisionStep $step, string $state) use ($cli): void {
			match ($state) {
				'skipped' => $cli->info(\sprintf('- %s: already done', $step->name)),
				'running' => $cli->writeLn(\sprintf('> %s', $step->name)),
				'done'    => $cli->success(\sprintf('  %s: ok', $step->name)),
				default   => null,
			};
		});

		$cli->success(\sprintf(
			'%d step(s) applied. What was installed is recorded in %s.',
			\count($ran),
			$manifest->path
		));
	}

	/**
	 * Shows what an earlier run installed.
	 */
	public function status(KliArgs $args): void
	{
		$cli      = $this->getCli();
		$host     = self::hostFromArgs($args);
		$manifest = ProvisionManifest::load((string) $args->get('manifest'), $host);
		$steps    = $manifest->steps();

		if ($args->get('json')) {
			$cli->writeJson([
				'manifest'    => $manifest->path,
				'provisioned' => !empty($steps),
				'steps'       => \array_map(static fn (string $step): array => [
					'step'       => $step,
					'applied_at' => $manifest->at($step),
				], $steps),
				'facts'       => HostFacts::of($host)->toArray(),
			]);
		}

		if (empty($steps)) {
			$cli->info(\sprintf(
				'No provision manifest at %s: this host was not provisioned by OZone.',
				$manifest->path
			));

			return;
		}

		$table = new KliTable();
		$table->addHeader('Step', 'step')->alignLeft();
		$table->addHeader('Applied', 'at')->alignLeft();
		$table->addRows(\array_map(static fn (string $step): array => [
			'step' => $step,
			'at'   => \date('Y-m-d H:i', (int) $manifest->at($step)),
		], $steps));

		$cli->writeLn((string) $table, false);
	}

	#[Override]
	protected function describe(): void
	{
		$this->description('Prepare a server to run OZone.');

		$provision = $this->action('provision', 'Install and configure what a server needs.');

		$provision->option('mode', 'm', [], 1)
			->description('bare: PHP-FPM, a web server and a database on the host. docker: Docker only.')
			->string()
			->def(Provisioner::MODE_BARE);
		$provision->option('web-server', 'w', [], 2)
			->description('nginx, apache, caddy, or none.')
			->string()
			->def('nginx');
		$provision->option('db', 'd', [], 3)
			->description('mysql, postgresql, or none for a managed database.')
			->string()
			->def('none');
		$provision->option('redis', 'r', [], 4)
			->description('Also install Redis, for the cache and the job queue.')
			->bool()
			->def(false);
		$provision->option('ssh-port', '', [], 5)
			->description('The SSH port the firewall keeps open.')
			->number()
			->def(22);
		$provision->option('domains', '', [], 6)
			->description('Comma-separated domains to request a TLS certificate for; none to skip.')
			->string()
			->def('');
		$provision->option('tls-email', '', [], 7)
			->description('The address to register the certificate with.')
			->string()
			->def('');
		$provision->option('no-firewall', '', [], 8)
			->description('Leave the firewall alone.')
			->bool()
			->def(false);
		$provision->option('dry-run', '', [], 9)
			->description('Print the plan and run nothing.')
			->bool()
			->def(false);
		$provision->option('yes', 'y', [], 10)
			->description('Do not ask for confirmation.')
			->bool()
			->def(false);
		$provision->option('manifest', '', [], 11)
			->description('Where to record what was installed.')
			->string()
			->def(ProvisionManifest::DEFAULT_PATH);
		$provision->option('node', '', [], 12)
			->description('Also install Node at this major version (bare mode), and check it: 22, say.')
			->string()
			->def('');
		$provision->option('no-db-admin', '', [], 13)
			->description('Make no administrator for the database (--db): its root signs in by its socket only.')
			->bool()
			->def(false);

		$provision->option('tls-dns', '', [], 14)
			->description('Prove the certificate through this DNS provider\'s API (cloudflare), as a wildcard needs.')
			->string()
			->def('');
		$provision->option('tls-dns-token-file', '', [], 15)
			->description('The file holding that provider\'s API token, written on the host for certbot alone.')
			->string()
			->def('');

		$provision->option('tls-http', '', [], 16)
			->description('Comma-separated hosts each given a certificate of its own, proved over HTTP (any web server).')
			->string()
			->def('');

		self::withHostOptions($provision);
		$provision->handler($this->provision(...));

		$status = $this->action('status', 'Show what an OZone provision run installed on this host.');
		$status->option('manifest', '', [], 1)
			->description('Where the manifest is.')
			->string()
			->def(ProvisionManifest::DEFAULT_PATH);

		self::withJsonSupport($status);
		self::withHostOptions($status);

		$status->handler($this->status(...));
	}

	/**
	 * Prints the plan, marking what an earlier run already did.
	 */
	private function showPlan(
		ProvisionPlan $plan,
		ProvisionManifest $manifest,
		HostInterface $host,
		PackageManager $manager
	): void {
		$cli = $this->getCli();

		$cli->writeLn(\sprintf('Host: %s', $host->describe()));
		$cli->writeLn(\sprintf('Package manager: %s', $manager->value));

		if (!$manager->isVerified()) {
			// apt and apk are provisioned for real by the container tests; the others are written
			// from their documented package splits. The apt map was wrong in exactly that way until
			// a container caught it, so say so instead of implying the same confidence.
			$cli->warn(\sprintf(
				'The %s package names are not covered by OZone\'s container tests. Run --dry-run'
					. ' first and check them.',
				$manager->value
			));
		}

		$cli->writeLn();

		foreach ($plan->steps() as $step) {
			$done = $manifest->has($step->name) || $step->isSatisfied($host);

			$cli->writeLn(\sprintf('%s %s -- %s', $done ? '[skip]' : '[ run]', $step->name, $step->reason));

			foreach ($step->commands as $command) {
				$cli->writeLn('        ' . $command);
			}
		}

		$cli->writeLn();
	}

	/**
	 * `--node`: a major version, or null when not given.
	 *
	 * @throws InvalidArgumentException when it is not a whole number
	 */
	private static function nodeMajor(mixed $value): ?int
	{
		$value = \trim((string) $value);

		if ('' === $value) {
			return null;
		}

		if (!\ctype_digit($value)) {
			throw new InvalidArgumentException(\sprintf('--node is a major version, such as 22: "%s" is not.', $value));
		}

		return (int) $value;
	}
}
