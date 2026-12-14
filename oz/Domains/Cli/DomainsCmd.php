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

namespace OZONE\Core\Domains\Cli;

use InvalidArgumentException;
use JsonException;
use Kli\KliArgs;
use Kli\Table\KliTable;
use Override;
use OZONE\Core\App\Keys;
use OZONE\Core\App\Settings;
use OZONE\Core\Cli\Command;
use OZONE\Core\Cli\Server\Enums\PackageManager;
use OZONE\Core\Cli\Server\Interfaces\HostInterface;
use OZONE\Core\Cli\Server\Provisioner;
use OZONE\Core\Cli\Server\ProvisionManifest;
use OZONE\Core\Cli\Server\SshHost;
use OZONE\Core\Cli\Utils\Utils;
use OZONE\Core\Db\OZDomain;
use OZONE\Core\Domains\CustomDomains;
use OZONE\Core\Domains\Enums\CertificateHolder;
use OZONE\Core\Domains\Enums\CertificateState;
use OZONE\Core\Domains\Enums\DomainActor;
use OZONE\Core\Domains\Enums\DomainReach;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Lang\I18n;
use OZONE\Core\Lang\I18nMessage;

/**
 * Class DomainsCmd.
 *
 * The attached domains for an operator with a shell, and `certify`, the one part of them that
 * needs root: it asks the certificates the server holds, installs the ones given by hand, and
 * removes the ones of domains detached since, through the provisioner's certificate steps.
 */
final class DomainsCmd extends Command
{
	/**
	 * Lists the attached domains.
	 */
	public function list(KliArgs $args): void
	{
		Utils::assertDatabaseAccess();

		$scope = (string) $args->get('scope');
		$items = \array_map(CustomDomains::toArray(...), CustomDomains::list('' === $scope ? null : $scope));
		$cli   = $this->getCli();

		if ($args->get('json')) {
			$cli->writeJson(['items' => $items]);
		}

		$table = new KliTable();
		$table->addHeader('Domain', 'host')->alignLeft();
		$table->addHeader('Scope', 'scope')->alignLeft();
		$table->addHeader('Served as', 'served_as')->alignLeft();
		$table->addHeader('Reach', 'reach')->alignLeft();
		$table->addHeader('Certificate', 'cert')->alignLeft();
		$table->addRows(\array_map(static fn (array $item): array => [
			'host'      => $item['host'],
			'scope'     => $item['scope'],
			'served_as' => (string) $item['served_as'],
			'reach'     => $item['reach']['state'],
			'cert'      => $item['cert']['holder'] . ', ' . $item['cert']['state'],
		], $items));

		$cli->writeLn((string) $table, false);
	}

	/**
	 * Attaches a domain, for the operators.
	 */
	public function attach(KliArgs $args): void
	{
		Utils::assertDatabaseAccess();

		$params = [];

		foreach (Utils::parseList((string) $args->get('params')) as $pair) {
			[$name, $value] = \array_pad(\explode('=', $pair, 2), 2, '');
			$params[\trim($name)] = \trim($value);
		}

		$domain = CustomDomains::attach(
			(string) $args->get('domain'),
			(string) $args->get('scope'),
			(string) $args->get('pattern'),
			$params,
			DomainActor::OPERATOR,
			null,
			'' === (string) $args->get('by-name') ? null : (string) $args->get('by-name'),
			CertificateHolder::from((string) $args->get('holder')),
			'' === (string) $args->get('proxy') ? null : (string) $args->get('proxy'),
		);

		$this->answer($args, CustomDomains::toArray($domain), \sprintf('%s is attached.', $domain->getHost()));
	}

	/**
	 * Detaches a domain.
	 */
	public function detach(KliArgs $args): void
	{
		Utils::assertDatabaseAccess();

		$domain = self::domain((string) $args->get('domain'));

		CustomDomains::detach($domain);

		$this->answer($args, ['host' => $domain->getHost()], \sprintf('%s is detached.', $domain->getHost()));
	}

	/**
	 * Asks a domain now, or every domain whose time has come.
	 */
	public function check(KliArgs $args): void
	{
		Utils::assertDatabaseAccess();

		$name = (string) $args->get('domain');

		if ('' === $name) {
			$count = CustomDomains::checkDue();

			$this->answer($args, ['checked' => $count], \sprintf('%d domain(s) asked.', $count));

			return;
		}

		$item = CustomDomains::toArray(CustomDomains::check(self::domain($name)));
		$why  = $item['reach']['why']['text'] ?? '';

		$line = \sprintf('%s: %s%s', $item['host'], $item['reach']['state'], '' === $why ? '' : ', ' . $why);

		$this->answer($args, $item, $line);
	}

	/**
	 * Puts the certificates in place on the server, which needs root there: asks the server's
	 * own for each domain that reaches the project and waits for one, installs those given by hand,
	 * removes those of domains detached since, then has the web server read them again.
	 */
	public function certify(KliArgs $args): void
	{
		Utils::assertDatabaseAccess();

		$cli     = $this->getCli();
		$dry_run = (bool) $args->get('dry-run');
		$host    = self::hostFromArgs($args);
		$host    = $host instanceof SshHost ? $host->asRoot() ?? $host : $host;

		if (!$dry_run && !$host->isRoot()) {
			$cli->error(\sprintf(
				'Putting certificates in place needs root on %s: run it as root, or with --host as a user'
					. ' whose sudo asks no password. Use --dry-run to see what it would do.',
				$host->describe()
			));

			return;
		}

		$manager  = PackageManager::detect($host);
		$manifest = ProvisionManifest::load((string) $args->get('manifest'), $host);
		$web      = (string) $args->get('web-server');
		$web      = '' === $web ? self::provisionedWebServer($manifest) : $web;
		$email    = (string) $args->get('tls-email');
		$email    = '' === $email ? (string) Settings::get('oz.domains', 'OZ_CUSTOM_DOMAINS_TLS_EMAIL', '') : $email;

		if (null === $web) {
			$cli->error('No web server was provisioned on this server: name the one serving the domains (--web-server).');

			return;
		}

		$record = self::recordPath();
		$owned  = self::readRecord($host, $record);
		$keep   = [];
		$report = ['issued' => [], 'installed' => [], 'removed' => [], 'failed' => []];
		$reload = false;

		foreach (CustomDomains::list() as $domain) {
			$name   = $domain->getHost();
			$holder = $domain->getCertHolder();
			$state  = $domain->getCertState();
			$given  = null !== $domain->getCertChain();

			if (CertificateHolder::SERVER === $holder) {
				if (CertificateState::VALID === $state) {
					$keep[] = $name;

					continue;
				}

				if (CertificateState::PENDING !== $state || DomainReach::REACHES !== $domain->getReach()) {
					// A certificate asked before and failed since, or one of a domain gone quiet, is kept.
					\in_array($name, $owned, true) && $keep[] = $name;

					continue;
				}

				if ('' === $email) {
					$cli->error(
						'No address to register the certificates with: set OZ_CUSTOM_DOMAINS_TLS_EMAIL'
							. ' (oz.domains) or pass --tls-email.'
					);

					return;
				}

				if ($dry_run) {
					$report['issued'][] = $name;
					$keep[]             = $name;

					continue;
				}

				$why = $this->issue($host, $manager, $manifest, $web, $email, $domain);

				if (null === $why) {
					$report['issued'][] = $name;
					$keep[]             = $name;
				} else {
					$report['failed'][] = ['host' => $name, 'why' => I18n::t($why)];
				}

				continue;
			}

			if (!$given) {
				continue;
			}

			$keep[] = $name;

			if (CertificateState::PENDING !== $state) {
				continue;
			}

			if (!$dry_run) {
				$this->install($host, $domain);
				$reload = true;
			}

			$report['installed'][] = $name;
		}

		foreach (\array_diff($owned, $keep) as $gone) {
			if (!$dry_run) {
				$this->remove($host, $manifest, $gone);
				$reload = true;
			}

			$report['removed'][] = $gone;
		}

		if (!$dry_run) {
			$keep = \array_values(\array_unique($keep));

			if (!$host->writeSecret($record, (string) \json_encode($keep, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES))) {
				throw new RuntimeException(\sprintf('Could not write %s on %s.', $record, $host->describe()));
			}

			if ($reload) {
				$command = new Provisioner($manager, web_server: $web)->reloadCommand();
				$output  = '';

				if (0 !== $host->run($command, $output)) {
					throw new RuntimeException(\sprintf('The web server could not be reloaded: %s', \trim($output)));
				}
			}
		}

		if ($args->get('json')) {
			$cli->writeJson($report + ['dry_run' => $dry_run], empty($report['failed']));
		}

		foreach (['issued', 'installed', 'removed'] as $what) {
			foreach ($report[$what] as $name) {
				$cli->success(\sprintf('%s: %s%s', $name, $what, $dry_run ? ' (--dry-run)' : ''));
			}
		}

		foreach ($report['failed'] as $failed) {
			$cli->warn(\sprintf('%s: not issued, %s', $failed['host'], $failed['why']));
		}
	}

	#[Override]
	protected function describe(): void
	{
		$this->description('Domains of their own attached to the host patterns of the scopes.');

		$list = $this->action('list', 'List the attached domains.');
		$list->option('scope', 's', [], 1)->description('Of this scope only.')->string()->def('');
		self::withJsonSupport($list);
		$list->handler($this->list(...));

		$attach = $this->action('attach', 'Attach a domain, as the operators.');
		$attach->option('domain', 'd', [], 1)->required()->description('The domain.')->string();
		$attach->option('scope', 's', [], 2)->required()->description('The scope serving the pattern.')->string();
		$attach->option('pattern', 'p', [], 3)->required()
			->description('The host pattern, as its routes declare it: {workspace}.example.com.')->string();
		$attach->option('params', '', [], 4)->required()
			->description('The value of each part of the pattern: workspace=atlantique, comma-separated.')->string();
		$attach->option('holder', '', [], 5)->description('Who holds the certificate: server, proxy or hand.')
			->string()->def(CertificateHolder::SERVER->value);
		$attach->option('proxy', '', [], 6)->description('The proxy in front, when it holds the certificate.')
			->string()->def('');
		$attach->option('by-name', '', [], 7)->description('Who attaches it, as it should be shown.')->string()->def('');
		self::withJsonSupport($attach);
		$attach->handler($this->attach(...));

		$detach = $this->action('detach', 'Detach a domain: it answers no more.');
		$detach->option('domain', 'd', [], 1)->required()->description('The domain.')->string();
		self::withJsonSupport($detach);
		$detach->handler($this->detach(...));

		$check = $this->action('check', 'Ask a domain now whether it reaches the project; without one, every domain due.');
		$check->option('domain', 'd', [], 1)->description('The domain.')->string()->def('');
		self::withJsonSupport($check);
		$check->handler($this->check(...));

		$certify = $this->action('certify', 'Put the certificates of the attached domains in place on the server (root).');
		$certify->option('web-server', 'w', [], 1)
			->description('The web server serving the domains: nginx, apache or caddy; the provisioned one by default.')
			->string()->def('');
		$certify->option('tls-email', '', [], 2)
			->description('The address certbot registers with; OZ_CUSTOM_DOMAINS_TLS_EMAIL by default.')
			->string()->def('');
		$certify->option('manifest', '', [], 3)
			->description('The provision manifest of the server.')
			->string()->def(ProvisionManifest::DEFAULT_PATH);
		$certify->option('dry-run', '', [], 4)->description('Say what would be done, and do nothing.')->bool()->def(false);
		self::withHostOptions($certify);
		self::withJsonSupport($certify);
		$certify->handler($this->certify(...));
	}

	/**
	 * Asks the server's own certificate of a domain: null once it is in place, else why not.
	 */
	private function issue(
		HostInterface $host,
		PackageManager $manager,
		ProvisionManifest $manifest,
		string $web,
		string $email,
		OZDomain $domain
	): ?I18nMessage {
		$name = $domain->getHost();

		// Asked because it is wanted now: a record of an earlier one must not skip the step, whose
		// certbot keeps a certificate still far from its expiry rather than asking it again.
		$manifest->forget(Provisioner::tlsHttpStepName($name));

		try {
			new Provisioner($manager, web_server: $web, tls_email: $email, tls_http: [$name])
				->tlsPlan()
				->run($host, $manifest);
		} catch (RuntimeException $e) {
			$output = \trim((string) ($e->getData(true)['_output'] ?? ''));
			$lines  = '' === $output ? [] : \preg_split('~\R~', $output);
			$why    = new I18nMessage('OZ_DOMAIN_CERT_NOT_ISSUED', [
				'error' => \mb_substr(\trim((string) \end($lines)), 0, 160),
			]);

			CustomDomains::recordCertificate($domain, null, $why);

			return $why;
		}

		$pem  = $host->readFile('/etc/letsencrypt/live/' . $name . '/cert.pem');
		$read = null === $pem ? false : \openssl_x509_parse($pem);

		CustomDomains::recordCertificate($domain, false === $read ? null : (int) ($read['validTo_time_t'] ?? 0));

		return null;
	}

	/**
	 * Installs what was given by hand where the web server reads it.
	 */
	private function install(HostInterface $host, OZDomain $domain): void
	{
		$given = CustomDomains::givenCertificate($domain);
		$dir   = Provisioner::certDir($domain->getHost());

		if (null === $given) {
			return;
		}

		// A link to certbot's directory, left by the server's own, gives way first.
		$output = '';
		$host->run(\sprintf('rm -rf %1$s && mkdir -p %1$s', \escapeshellarg($dir)), $output);

		if (!$host->writeSecret($dir . '/fullchain.pem', $given['chain'])
			|| !$host->writeSecret($dir . '/privkey.pem', $given['key'])
		) {
			throw new RuntimeException(\sprintf(
				'Could not write the certificate of %s on %s.',
				$domain->getHost(),
				$host->describe()
			));
		}

		$valid_to = $domain->getCertValidTO();

		CustomDomains::recordCertificate($domain, null === $valid_to ? null : (int) $valid_to);
	}

	/**
	 * Removes the certificate of a domain detached since, and forgets that it was asked.
	 */
	private function remove(HostInterface $host, ProvisionManifest $manifest, string $name): void
	{
		$output = '';

		$host->run(\sprintf('rm -rf %s', \escapeshellarg(Provisioner::certDir($name))), $output);

		if ($manifest->has(Provisioner::tlsHttpStepName($name))) {
			$host->run(\sprintf('certbot delete --non-interactive --cert-name %s', \escapeshellarg($name)), $output);
			$manifest->forget(Provisioner::tlsHttpStepName($name))->save();
		}
	}

	/**
	 * The web server a provision installed, read from its manifest.
	 */
	private static function provisionedWebServer(ProvisionManifest $manifest): ?string
	{
		foreach ($manifest->steps() as $step) {
			if (\str_starts_with($step, 'web:')) {
				return \substr($step, 4);
			}
		}

		return null;
	}

	/**
	 * Where the server keeps the hosts whose certificates this project put in place: several
	 * projects may share a server, and each removes its own only.
	 */
	private static function recordPath(): string
	{
		$project = \substr(\hash('sha256', 'oz-domains:' . Keys::secret()), 0, 16);

		return \sprintf('%s/.projects/%s.json', Provisioner::CERTS_DIR, $project);
	}

	/**
	 * The hosts that record lists.
	 *
	 * @return list<string>
	 */
	private static function readRecord(HostInterface $host, string $path): array
	{
		$content = $host->readFile($path);

		if (null === $content) {
			return [];
		}

		try {
			$hosts = \json_decode($content, true, 2, \JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			return [];
		}

		return \is_array($hosts)
			? \array_values(\array_filter($hosts, static fn ($h): bool => \is_string($h) && Provisioner::isCertifiableHost($h)))
			: [];
	}

	/**
	 * An attached domain, by its host.
	 *
	 * @throws InvalidArgumentException when none is
	 */
	private static function domain(string $host): OZDomain
	{
		$domain = CustomDomains::get($host);

		if (null === $domain) {
			throw new InvalidArgumentException(\sprintf('No domain "%s" is attached.', $host));
		}

		return $domain;
	}

	/**
	 * Answers a command: in JSON with --json, else as a line.
	 *
	 * @param array<string, mixed> $data
	 */
	private function answer(KliArgs $args, array $data, string $line): void
	{
		$cli = $this->getCli();

		if ($args->get('json')) {
			$cli->writeJson($data);
		}

		$cli->success($line);
	}
}
