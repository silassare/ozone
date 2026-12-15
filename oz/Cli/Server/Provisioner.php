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

namespace OZONE\Core\Cli\Server;

use InvalidArgumentException;
use OZONE\Core\Cli\Cmd\DbCmd;
use OZONE\Core\Cli\Server\Enums\PackageManager;
use OZONE\Core\Cli\Server\Interfaces\HostInterface;
use OZONE\Core\Cli\Utils\Requirements;

/**
 * Class Provisioner.
 *
 * Turns the options of `oz server provision` into a {@see ProvisionPlan}.
 *
 * Building a plan runs nothing and needs no privileges: it is a pure function of the options and the
 * package manager, which is what makes `--dry-run` honest and the whole thing testable for every
 * distribution from one machine.
 */
final readonly class Provisioner
{
	public const string MODE_BARE   = 'bare';
	public const string MODE_DOCKER = 'docker';

	/**
	 * The PHP repository used where a distribution's own PHP is older than OZone's minimum.
	 *
	 * Debian and Ubuntu ship one series per release and it is often behind -- Debian 13 has 8.4 --
	 * while `deb.sury.org` carries every supported series for both. The keyring goes in a file of
	 * its own and the source trusts that file alone (`Signed-By`), so it signs nothing else, and the
	 * download is checked against the digest rather than trusted for having arrived over TLS.
	 */
	public const string PHP_REPO_KEY_URL    = 'https://packages.sury.org/php/apt.gpg';
	public const string PHP_REPO_KEY_SHA256 = 'b486fd5488185c4c46467960fa69c53d5085fec492cf76b9eaf3db33561c9d7c';
	public const string PHP_REPO_KEYRING    = '/usr/share/keyrings/debsuryorg-archive-keyring.gpg';
	public const string PHP_REPO_SOURCES    = '/etc/apt/sources.list.d/php.sources';

	/**
	 * Node's repository, for `--node` on apt and dnf, whose distributions ship one Node major per
	 * release, often not the one asked for: NodeSource's, a repository per major. As for PHP's, each
	 * key is checked against its digest and trusted by its own repository alone.
	 */
	public const string NODE_DEB_KEY_URL    = 'https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key';
	public const string NODE_DEB_KEY_SHA256 = 'b42e0321dabdc24e892115da705cf061167eac12a317f23d329862d0aa0a271d';
	public const string NODE_DEB_KEYRING    = '/usr/share/keyrings/nodesource.asc';
	public const string NODE_DEB_SOURCES    = '/etc/apt/sources.list.d/nodesource.sources';
	public const string NODE_DEB_PIN        = '/etc/apt/preferences.d/nodesource';
	public const string NODE_RPM_KEY_URL    = 'https://rpm.nodesource.com/gpgkey/ns-operations-public.key';
	public const string NODE_RPM_KEY_SHA256 = 'cfb2b38ceed5893e02d77a9fb3755f70eeea40e5740505fd02307f0814bc3519';
	public const string NODE_RPM_KEY        = '/etc/pki/rpm-gpg/nodesource.key';
	public const string NODE_RPM_REPO       = '/etc/yum.repos.d/nodesource-nodejs.repo';

	/**
	 * The database administrator a provision makes, a user of the server's own rather than its root,
	 * which on a fresh server signs in through the system's socket only and so cannot be reached by
	 * the projects or by a tool over the network.
	 */
	public const string DB_ADMIN_USER = 'oz_admin';

	/** The directory {@see self::dbAdminEnv()}'s files are kept in. */
	public const string DB_ADMIN_DIR = '/etc/ozone';

	public const array WEB_SERVERS = ['nginx', 'apache', 'caddy', 'none'];

	/** The Apache modules the sites `oz deploy init` writes use, as `a2enmod` names them. */
	public const array APACHE_MODULES = ['rewrite', 'headers', 'proxy_fcgi'];

	/**
	 * The DNS providers a certificate may be proved through, by name, with what certbot needs of
	 * each: its plugin, and the line of its credentials file holding the API token. A DNS challenge
	 * is the only one a wildcard name (`*.example.com`) can be issued with.
	 */
	public const array TLS_DNS_PROVIDERS = [
		'cloudflare' => ['plugin' => 'dns-cloudflare', 'token' => 'dns_cloudflare_api_token'],
	];
	public const array DATABASES   = ['mysql', 'postgresql', 'none'];

	/**
	 * Where certbot writes the answer to an HTTP challenge (`certbot --webroot`), under
	 * `.well-known/acme-challenge/`: any web server proves a host by serving that path of every
	 * host from here, which is what lets one way of asking work for nginx, Apache and Caddy alike.
	 */
	public const string ACME_WEBROOT = '/var/lib/ozone/acme';

	/**
	 * Where the web server finds each host's certificate, `<dir>/<host>/fullchain.pem` and
	 * `privkey.pem`, whoever holds it: a link to certbot's own directory for a host proved over
	 * HTTP, the files themselves for one given by hand. One path per host, so the web server's
	 * configuration names it once (`$ssl_server_name` in nginx) and never by who issued it.
	 */
	public const string CERTS_DIR = '/etc/ozone/certs';

	/**
	 * @param PackageManager $manager    the package manager to write the plan for
	 * @param string         $mode       {@see self::MODE_BARE} or {@see self::MODE_DOCKER}
	 * @param string         $web_server one of {@see self::WEB_SERVERS}
	 * @param string         $database   one of {@see self::DATABASES}
	 * @param bool           $redis      whether to install Redis
	 * @param int            $ssh_port   the SSH port the firewall must keep open
	 * @param list<string>   $domains    the domains to request a certificate for; none to skip TLS
	 * @param string         $tls_email  the address certbot registers
	 * @param bool           $firewall   whether to configure the firewall
	 * @param null|int       $node       the Node major version to install and pin, or null for none
	 * @param bool           $db_admin   whether to make the database's administrator, {@see self::DB_ADMIN_USER}
	 * @param null|string    $tls_dns    the DNS provider the certificate is proved through, one of
	 *                                   {@see self::TLS_DNS_PROVIDERS}; null to prove it over HTTP
	 * @param list<string>   $tls_http   hosts each given a certificate of its own, proved over HTTP
	 *                                   through {@see self::ACME_WEBROOT}, besides the one of $domains
	 */
	public function __construct(
		private PackageManager $manager,
		private string $mode = self::MODE_BARE,
		private string $web_server = 'nginx',
		private string $database = 'none',
		private bool $redis = false,
		private int $ssh_port = 22,
		private array $domains = [],
		private string $tls_email = '',
		private bool $firewall = true,
		private ?int $node = null,
		private bool $db_admin = true,
		private ?string $tls_dns = null,
		private array $tls_http = [],
	) {
		if (!$this->manager->isServerTarget()) {
			throw new InvalidArgumentException(\sprintf(
				PackageManager::BREW === $this->manager
					? 'Homebrew is a developer machine, not a server: there is no systemd and no'
					. ' distribution service names to configure. Use Docker locally, or run this on'
					. ' the Linux host you are deploying to.'
					: 'No supported package manager found (apt, apk, dnf, pacman). Install what'
					. ' `oz doctor check` reports yourself, or run OZone in Docker.%s',
				''
			));
		}

		if (!\in_array($this->mode, [self::MODE_BARE, self::MODE_DOCKER], true)) {
			throw new InvalidArgumentException(\sprintf('Unknown provision mode "%s".', $this->mode));
		}

		if (!\in_array($this->web_server, self::WEB_SERVERS, true)) {
			throw new InvalidArgumentException(\sprintf('Unknown web server "%s".', $this->web_server));
		}

		if (!\in_array($this->database, self::DATABASES, true)) {
			throw new InvalidArgumentException(\sprintf('Unknown database "%s".', $this->database));
		}

		if (null !== $this->node && $this->node < 1) {
			throw new InvalidArgumentException(\sprintf(
				'--node is a major version, such as 22: %d is not.',
				$this->node
			));
		}

		if (null !== $this->node && self::MODE_DOCKER === $this->mode) {
			throw new InvalidArgumentException(
				'--node is for a bare server: in Docker, Node is in the image (`oz deploy init` writes it).'
			);
		}

		if (!empty($this->domains) && '' === $this->tls_email) {
			throw new InvalidArgumentException('A TLS certificate needs an email address (--tls-email).');
		}

		if (null !== $this->tls_dns && !isset(self::TLS_DNS_PROVIDERS[$this->tls_dns])) {
			throw new InvalidArgumentException(\sprintf(
				'Unknown DNS provider "%s": %s.',
				$this->tls_dns,
				\implode(', ', \array_keys(self::TLS_DNS_PROVIDERS))
			));
		}

		if (null !== $this->tls_dns && empty($this->domains)) {
			throw new InvalidArgumentException('--tls-dns proves a certificate: name its domains (--domains).');
		}

		foreach ($this->tls_http as $host) {
			if (!self::isCertifiableHost($host)) {
				throw new InvalidArgumentException(\sprintf(
					'%s cannot be proved over HTTP: a host name is, and a wildcard only through DNS.',
					$host
				));
			}
		}

		if (!empty($this->tls_http)) {
			if ('' === $this->tls_email) {
				throw new InvalidArgumentException('A TLS certificate needs an email address (--tls-email).');
			}

			if (self::MODE_BARE !== $this->mode || 'none' === $this->web_server) {
				throw new InvalidArgumentException(
					'--tls-http proves a host through the web server this server runs: a bare server with'
						. ' one (--web-server).'
				);
			}
		}

		// Over HTTP, certbot proves the domains through the web server it configures, and renews
		// them through it: a bare server without one has nothing to prove them with. Certbot's
		// standalone challenge would bind port 80 itself, which works on the day and fails at every
		// renewal once anything serves port 80, so it is refused here rather than half-supported.
		if (
			null === $this->tls_dns
			&& !empty($this->domains)
			&& self::MODE_BARE === $this->mode
			&& 'none' === $this->web_server
		) {
			throw new InvalidArgumentException(
				'--domains proved over HTTP needs the web server this server runs (--web-server),'
					. ' or a proof through DNS (--tls-dns).'
			);
		}

		if (null === $this->tls_dns) {
			foreach ($this->domains as $domain) {
				if (\str_starts_with($domain, '*.')) {
					throw new InvalidArgumentException(\sprintf(
						'A wildcard name (%s) is proved through DNS only: name the provider (--tls-dns).',
						$domain
					));
				}
			}
		}
	}

	/**
	 * Where a DNS provider's credentials are kept for certbot, readable by root alone: written by
	 * whoever runs the plan ({@see HostInterface::writeSecret()}), before it runs.
	 *
	 * @param string $provider one of {@see self::TLS_DNS_PROVIDERS}
	 */
	public static function dnsCredentialsPath(string $provider): string
	{
		return \sprintf('%s/certbot-%s.ini', self::DB_ADMIN_DIR, $provider);
	}

	/**
	 * What that file holds for an API token.
	 *
	 * @param string $provider one of {@see self::TLS_DNS_PROVIDERS}
	 */
	public static function dnsCredentials(string $provider, string $token): string
	{
		$known = self::TLS_DNS_PROVIDERS[$provider] ?? null;

		if (null === $known) {
			throw new InvalidArgumentException(\sprintf('Unknown DNS provider "%s".', $provider));
		}

		// A file's last newline is not part of the token; a line break inside it would add a line.
		$token = \trim($token);

		if ('' === $token || 1 === \preg_match('~[\\r\\n]~', $token)) {
			throw new InvalidArgumentException('A DNS provider\'s API token is one line of text.');
		}

		return $known['token'] . ' = ' . $token . \PHP_EOL;
	}

	/**
	 * The name certbot keeps a certificate under, `/etc/letsencrypt/live/<name>/`: the first
	 * domain, a wildcard's without its `*.`, so a web server's configuration can name the files.
	 *
	 * @param list<string> $domains
	 */
	public static function certName(array $domains): string
	{
		$first = (string) ($domains[0] ?? '');

		return \str_starts_with($first, '*.') ? \substr($first, 2) : $first;
	}

	/**
	 * Where the web server reads a host's certificate and key: {@see self::CERTS_DIR}.
	 */
	public static function certDir(string $host): string
	{
		return self::CERTS_DIR . '/' . \strtolower($host);
	}

	/**
	 * Whether a host can be given a certificate of its own over HTTP: a host name of two labels at
	 * least, none of them a wildcard, nothing a shell or a path could read otherwise.
	 */
	public static function isCertifiableHost(string $host): bool
	{
		return \strlen($host) <= 253
			&& 1 === \preg_match('~^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$~D', $host);
	}

	/**
	 * The command that has the web server read its certificates again: run once a certificate is
	 * issued, renewed, given or removed.
	 */
	public function reloadCommand(): string
	{
		return \sprintf('systemctl reload %s', \escapeshellarg((string) $this->manager->serviceName($this->web_server)));
	}

	/**
	 * The certificate steps alone, for a server already prepared: what `oz domains certify` runs.
	 */
	public function tlsPlan(): ProvisionPlan
	{
		$plan = new ProvisionPlan();

		$this->planTls($plan);

		return $plan;
	}

	/**
	 * The name of the step asking a host's own certificate, recorded in the manifest: forgotten
	 * when that certificate is removed, so the host can be asked again.
	 */
	public static function tlsHttpStepName(string $host): string
	{
		return 'tls:http:' . \strtolower($host);
	}

	/**
	 * Where a database's administrator's user and password are kept, readable by root alone, under
	 * the names `oz db create` and `oz db check-admin` read from the environment: loading the file is
	 * enough. One per database, as a server may hold both.
	 *
	 * @param string $database one of {@see self::DATABASES} but `none`
	 */
	public static function dbAdminEnv(string $database): string
	{
		return \sprintf('%s/db-admin.%s.env', self::DB_ADMIN_DIR, $database);
	}

	/**
	 * The plan for these options.
	 */
	public function plan(): ProvisionPlan
	{
		$plan = new ProvisionPlan();

		if (null !== ($refresh = $this->manager->refreshCommand())) {
			$plan->add(new ProvisionStep(
				'packages:refresh',
				'Refresh the package index.',
				[$refresh],
			));
		}

		self::MODE_DOCKER === $this->mode ? $this->planDocker($plan) : $this->planBare($plan);

		// The firewall comes last, and only opens ports for what was installed: enabling it before
		// the services exist would deny traffic to a half-provisioned host.
		$this->planFirewall($plan);

		return $plan;
	}

	/**
	 * Adds the PHP repository when the distribution does not carry the series OZone runs on.
	 *
	 * Nothing is added when it does: a server whose own index has the packages gets no third-party
	 * source. {@see self::PHP_REPO_KEY_URL} for what is trusted and how.
	 */
	private function phpRepositoryStep(): ProvisionStep
	{
		$cli = $this->manager->phpCliPackage();

		return new ProvisionStep(
			'php:repository',
			\sprintf('A repository carrying %s, when the distribution does not.', $cli),
			[\sprintf(
				'if apt-cache policy %1$s 2>/dev/null | grep -q \'Candidate: [0-9]\'; then' . \PHP_EOL
				. '  echo "%1$s is in the distribution index: no PHP repository added."' . \PHP_EOL
				. 'else' . \PHP_EOL
				. '  %2$s' . \PHP_EOL
				. '  wget -qO %3$s.new %4$s || { echo "Cannot fetch %4$s." >&2; exit 1; }' . \PHP_EOL
				. '  echo "%5$s  %3$s.new" | sha256sum -c - >/dev/null 2>&1 || {' . \PHP_EOL
				. '    rm -f %3$s.new;' . \PHP_EOL
				. '    echo "The key at %4$s is not the one OZone pins (%5$s)." >&2;' . \PHP_EOL
				. '    exit 1; }' . \PHP_EOL
				. '  mv %3$s.new %3$s' . \PHP_EOL
				. '  . /etc/os-release' . \PHP_EOL
				. '  printf \'Types: deb\nURIs: %6$s\nSuites: %%s\nComponents: main\nSigned-By: %3$s\n\''
				. ' "$VERSION_CODENAME" > %7$s' . \PHP_EOL
				. '  apt-get update -qq' . \PHP_EOL
				. 'fi',
				$cli,
				$this->manager->installCommand(['ca-certificates', 'wget']),
				self::PHP_REPO_KEYRING,
				self::PHP_REPO_KEY_URL,
				self::PHP_REPO_KEY_SHA256,
				\dirname(self::PHP_REPO_KEY_URL) . '/',
				self::PHP_REPO_SOURCES,
			)],
		);
	}

	/**
	 * PHP-FPM, a web server, a database and Redis, installed on the host.
	 */
	private function planBare(ProvisionPlan $plan): void
	{
		$this->planPhp($plan, true);

		$services = [$this->manager->phpFpmService()];

		if ('none' !== $this->web_server) {
			$package = (string) $this->manager->servicePackage($this->web_server);

			// The binary is not always the package name: Apache is apache2 on Debian, httpd on
			// Fedora.
			$binary = match ($this->web_server) {
				'apache' => PackageManager::DNF === $this->manager ? 'httpd' : 'apache2',
				default  => $this->web_server,
			};

			$plan->add(new ProvisionStep(
				'web:' . $this->web_server,
				\sprintf('The %s web server.', $this->web_server),
				[$this->manager->installCommand([$package])],
				static fn (HostInterface $host): bool => $host->hasBinary($binary),
			));

			// Its own step, so a server whose nginx was there before gets it too: the sites
			// `oz deploy init` generates compress with it.
			$brotli = 'nginx' === $this->web_server ? $this->manager->nginxBrotliPackages() : [];

			if ([] !== $brotli) {
				$plan->add(new ProvisionStep(
					'web:nginx-brotli',
					'nginx\'s brotli module, which the generated sites compress with besides gzip.',
					[$this->manager->installCommand($brotli)],
				));
			}

			// The modules the sites `oz deploy init` writes need, where the distribution's Apache does
			// not load them. Its own step, so an Apache already there gets them too; each command
			// leaves a module already loaded as it is.
			$modules = 'apache' === $this->web_server ? $this->manager->apacheModulesCommands(self::APACHE_MODULES) : [];

			if ([] !== $modules) {
				$plan->add(new ProvisionStep(
					'web:apache-modules',
					'Apache\'s modules the generated sites need: rewrite, headers and proxy_fcgi.',
					$modules,
				));
			}

			$services[] = $package;
		}

		if ('none' !== $this->database) {
			$package  = (string) $this->manager->servicePackage($this->database);
			$packages = [$package];
			// PHP's driver for it, else no project on this server reaches it.
			$driver = $this->manager->phpExtensionPackage('mysql' === $this->database ? 'pdo_mysql' : 'pdo_pgsql');

			if (null !== $driver) {
				$packages[] = $driver;
			}

			$commands = [$this->manager->installCommand($packages)];

			// Fedora's PostgreSQL starts with no data directory: it is made once, before the service
			// is started.
			if ('postgresql' === $this->database && PackageManager::DNF === $this->manager) {
				$commands[] = 'test -f /var/lib/pgsql/data/PG_VERSION || postgresql-setup --initdb';
			}

			$plan->add(new ProvisionStep(
				'db:' . $this->database,
				\sprintf('The %s server, and PHP\'s driver for it. Use --db=none for a managed database.', $this->database),
				$commands,
			));

			$services[] = (string) $this->manager->serviceName($this->database);
		}

		if ($this->redis) {
			$package = (string) $this->manager->servicePackage('redis');

			$plan->add(new ProvisionStep(
				'redis',
				'Redis, for the cache and the job queue.',
				[$this->manager->installCommand([$package])],
			));

			$services[] = $package;
		}

		if (null !== $this->node) {
			$this->planNode($plan, $this->node);
		}

		foreach ($services as $service) {
			$plan->add(self::serviceStep($service));
		}

		if ('none' !== $this->database && $this->db_admin) {
			$plan->add($this->dbAdminStep());
		}

		$this->planTls($plan);
	}

	/**
	 * PHP at the series OZone requires, its extensions, and PHP-FPM when asked; the series checked,
	 * since a distribution's own may be older.
	 *
	 * @param bool $project whether a loaded project's own extensions are installed too
	 */
	private function planPhp(ProvisionPlan $plan, bool $fpm, bool $project = true): void
	{
		$packages = [$this->manager->phpCliPackage()];

		if ($fpm) {
			$packages[] = $this->manager->phpFpmPackage();
		}

		foreach (Requirements::extensions($project) as $extension) {
			$package = $this->manager->phpExtensionPackage($extension);

			// null: the distribution builds the extension into PHP, so there is nothing to install.
			if (null !== $package) {
				$packages[] = $package;
			}
		}

		if (PackageManager::APT === $this->manager) {
			$plan->add($this->phpRepositoryStep());
		}

		$plan->add(new ProvisionStep(
			'php',
			$fpm
				? 'PHP (its command line and FPM) and the extensions OZone requires.'
				: 'PHP\'s command line and the extensions OZone requires.',
			[$this->manager->installCommand(\array_values(\array_unique($packages)))],
		));

		// A distribution ships one PHP series (Debian 12 has 8.2): installed is not enough, it must
		// be one OZone runs on, else the provision stops here rather than leave a server that cannot.
		$min = Requirements::minPhpVersion();
		$php = $this->manager->phpBinary();

		$plan->add(new ProvisionStep(
			'php:version',
			\sprintf('PHP %s or newer, which OZone needs: the distribution\'s is checked.', $min),
			[\sprintf(
				'%1$s -r %2$s %3$s || { echo "OZone needs PHP %3$s or newer, this server has $(%1$s -r %4$s):'
				. ' its distribution ships an older one and no repository carrying %3$s was added.'
				. ' Use a distribution whose PHP is %3$s or newer, or add a repository that has it." >&2;'
				. ' exit 1; }',
				$php,
				\escapeshellarg('exit(version_compare(PHP_VERSION, $argv[1], ">=") ? 0 : 1);'),
				$min,
				\escapeshellarg('echo PHP_VERSION;'),
			)],
		));
	}

	/**
	 * Starts a service, and starts it at boot.
	 *
	 * A step per service, as the manifest records a step by its name: a later provision that adds a
	 * service starts it, where one step for them all, done once, would be skipped and leave it
	 * installed and stopped.
	 */
	private static function serviceStep(string $service): ProvisionStep
	{
		return new ProvisionStep(
			'service:' . $service,
			\sprintf('Start %s, and start it at boot.', $service),
			[\sprintf('systemctl enable --now %s', \escapeshellarg($service))],
		);
	}

	/**
	 * The database's administrator, {@see self::DB_ADMIN_USER}, made through the root's socket
	 * login, which a fresh server has and nothing off the server can use.
	 *
	 * Its password is drawn on the server and handed to the database client on its standard input,
	 * so it is in no plan, no manifest and no process's arguments; it is kept in
	 * {@see self::dbAdminEnv()}. Run again, the user is kept and given a new password. It reaches the
	 * server on its own host only (`localhost`), which is how a provisioned server's database listens.
	 *
	 * On MySQL it holds every right with the grant option. On PostgreSQL it may create databases and
	 * roles, and is given what it needs to hand a database to a role it made (PostgreSQL 16 and later).
	 */
	private function dbAdminStep(): ProvisionStep
	{
		$user = self::DB_ADMIN_USER;
		$file = self::dbAdminEnv($this->database);
		$sql  = 'mysql' === $this->database
			? 'mysql --protocol=socket -u root <<SQL' . \PHP_EOL
				. \sprintf('CREATE USER IF NOT EXISTS \'%s\'@\'localhost\' IDENTIFIED BY \'$pw\';', $user) . \PHP_EOL
				. \sprintf('ALTER USER \'%s\'@\'localhost\' IDENTIFIED BY \'$pw\';', $user) . \PHP_EOL
				. \sprintf('GRANT ALL PRIVILEGES ON *.* TO \'%s\'@\'localhost\' WITH GRANT OPTION;', $user) . \PHP_EOL
				. 'SQL'
			: 'su postgres -s /bin/sh -c \'psql -q -v ON_ERROR_STOP=1 -d postgres\' <<SQL' . \PHP_EOL
				. \sprintf(
					'DO \\$\\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = \'%1$s\') THEN CREATE ROLE %1$s; END IF; END \\$\\$;',
					$user
				) . \PHP_EOL
				. \sprintf('ALTER ROLE %s LOGIN CREATEDB CREATEROLE PASSWORD \'$pw\';', $user) . \PHP_EOL
				. \sprintf('ALTER ROLE %s SET createrole_self_grant = \'set, inherit\';', $user) . \PHP_EOL
				. 'SQL';

		return new ProvisionStep(
			'db:' . $this->database . ':admin',
			\sprintf('A %s administrator, %s, whose password is kept in %s for oz db create.', $this->database, $user, $file),
			[
				// Any failure stops the step before the file is written: no file, no administrator.
				'set -e' . \PHP_EOL
				. 'umask 077' . \PHP_EOL
				. \sprintf('mkdir -p %s', self::DB_ADMIN_DIR) . \PHP_EOL
				. 'pw=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d \' \\n\')' . \PHP_EOL
				. $sql . \PHP_EOL
				. \sprintf(
					'printf \'%1$s=%2$s\\n%3$s=%%s\\n\' "$pw" > %4$s.new && mv %4$s.new %4$s',
					DbCmd::ADMIN_USER,
					$user,
					DbCmd::ADMIN_PASS,
					$file
				),
			],
			static fn (HostInterface $host): bool => $host->exists($file),
		);
	}

	/**
	 * Node, at the major asked for: from NodeSource on apt and dnf, from the distribution elsewhere,
	 * and checked either way, so a server whose Node is another major stops here.
	 */
	private function planNode(ProvisionPlan $plan, int $major): void
	{
		$fetch = static fn (string $url, string $file, string $sha256): string => \sprintf(
			'wget -qO %1$s.new %2$s || { echo "Cannot fetch %2$s." >&2; exit 1; }' . \PHP_EOL
			. 'echo "%3$s  %1$s.new" | sha256sum -c - >/dev/null 2>&1 || {' . \PHP_EOL
			. '  rm -f %1$s.new;' . \PHP_EOL
			. '  echo "The key at %2$s is not the one OZone pins (%3$s)." >&2;' . \PHP_EOL
			. '  exit 1; }' . \PHP_EOL
			. 'mv %1$s.new %1$s',
			$file,
			$url,
			$sha256,
		);

		if (PackageManager::APT === $this->manager) {
			$plan->add(new ProvisionStep(
				'node:repository',
				\sprintf('NodeSource\'s repository of Node %d, preferred over the distribution\'s Node.', $major),
				[
					$this->manager->installCommand(['ca-certificates', 'wget']),
					$fetch(self::NODE_DEB_KEY_URL, self::NODE_DEB_KEYRING, self::NODE_DEB_KEY_SHA256),
					\sprintf(
						'printf \'Types: deb\nURIs: https://deb.nodesource.com/node_%d.x\nSuites: nodistro\n'
						. 'Components: main\nSigned-By: %s\n\' > %s',
						$major,
						self::NODE_DEB_KEYRING,
						self::NODE_DEB_SOURCES,
					),
					\sprintf(
						'printf \'Package: nodejs\nPin: origin deb.nodesource.com\nPin-Priority: 1001\n\' > %s',
						self::NODE_DEB_PIN,
					),
					'apt-get update -qq',
				],
			));
		} elseif (PackageManager::DNF === $this->manager) {
			$plan->add(new ProvisionStep(
				'node:repository',
				\sprintf('NodeSource\'s repository of Node %d, preferred over the distribution\'s Node.', $major),
				[
					$this->manager->installCommand(['ca-certificates', 'wget']),
					$fetch(self::NODE_RPM_KEY_URL, self::NODE_RPM_KEY, self::NODE_RPM_KEY_SHA256),
					\sprintf(
						'printf \'[nodesource-nodejs]\nname=Node.js %1$d (NodeSource)\n'
						. 'baseurl=https://rpm.nodesource.com/pub_%1$d.x/nodistro/nodejs/$basearch\n'
						. 'priority=9\nenabled=1\ngpgcheck=1\ngpgkey=file://%2$s\nmodule_hotfixes=1\n\' > %3$s',
						$major,
						self::NODE_RPM_KEY,
						self::NODE_RPM_REPO,
					),
				],
			));
		}

		$plan->add(new ProvisionStep(
			'node',
			\sprintf('Node %d, which the project\'s programs run on.', $major),
			[$this->manager->installCommand(['nodejs'])],
		));

		$plan->add(new ProvisionStep(
			'node:version',
			\sprintf('Node %d, checked: the distribution\'s may be another major.', $major),
			[\sprintf(
				'test "$(node -p \'process.versions.node.split(".")[0]\')" = %1$d || { echo "Node %1$d was asked for,'
				. ' this server has $(node --version 2>/dev/null || echo none): its distribution ships another'
				. ' major and no repository of %1$d was added for it. Install Node %1$d yourself, or ask for'
				. ' the major the distribution has." >&2; exit 1; }',
				$major,
			)],
		));
	}

	/**
	 * The plan of what OZone's own installer installs on a machine, as root: PHP's command line, its
	 * extensions and git, and Node at a major when asked. No PHP-FPM, no service, nothing a server
	 * runs: those are {@see self::plan()}'s. The steps are this class's own, so the installer and a
	 * provision install PHP and Node the same way, through the same pinned repositories.
	 *
	 * @param bool $php whether to install PHP's command line, its extensions and git
	 */
	public function machinePlan(bool $php): ProvisionPlan
	{
		$plan = new ProvisionPlan();

		if (null !== ($refresh = $this->manager->refreshCommand())) {
			$plan->add(new ProvisionStep(
				'packages:refresh',
				'Refresh the package index.',
				[$refresh],
			));
		}

		if ($php) {
			// OZone's own extensions: no project is installed with it.
			$this->planPhp($plan, false, false);

			$plan->add(new ProvisionStep(
				'git',
				'git, which Composer fetches packages with.',
				[$this->manager->installCommand(['git'])],
			));
		}

		if (null !== $this->node) {
			$this->planNode($plan, $this->node);
		}

		return $plan;
	}

	/**
	 * Docker only: the rest of a project's deployment is generated by `oz deploy init`.
	 */
	private function planDocker(ProvisionPlan $plan): void
	{
		$packages = match ($this->manager) {
			PackageManager::APT    => ['docker.io', 'docker-compose-plugin'],
			PackageManager::DNF    => ['docker', 'docker-compose-plugin'],
			PackageManager::PACMAN => ['docker', 'docker-compose'],
			PackageManager::APK    => ['docker', 'docker-cli-compose'],
			default                => ['docker'],
		};

		$plan->add(new ProvisionStep(
			'docker',
			'Docker and the compose plugin.',
			[$this->manager->installCommand($packages)],
			static fn (HostInterface $host): bool => $host->hasBinary('docker'),
		));

		$plan->add(self::serviceStep('docker'));
	}

	/**
	 * A certificate for the given domains, when any.
	 */
	private function planTls(ProvisionPlan $plan): void
	{
		if (!empty($this->domains)) {
			$this->planSharedTls($plan);
		}

		if (!empty($this->tls_http)) {
			$this->planHostsTls($plan);
		}
	}

	/**
	 * A certificate of its own for each host of `$tls_http`, proved over HTTP: one certbot run per
	 * host, so a host that cannot be proved (its name points elsewhere, a CAA record refuses the
	 * authority) fails its own step and none of the others'.
	 *
	 * `--webroot` and not a web server's plugin: certbot writes the challenge's answer into
	 * {@see self::ACME_WEBROOT}, which every web server serves the same way, and edits no web
	 * server's configuration. The reload is saved in certbot's renewal configuration
	 * (`--deploy-hook`), so a renewal reloads the web server too.
	 */
	private function planHostsTls(ProvisionPlan $plan): void
	{
		$reload = $this->reloadCommand();

		$plan->add(new ProvisionStep(
			'tls:http',
			\sprintf('certbot, and %s, where the web server finds the answers to HTTP challenges.', self::ACME_WEBROOT),
			[
				$this->manager->installCommand([(string) $this->manager->servicePackage('certbot')]),
				\sprintf('mkdir -p %s %s', self::ACME_WEBROOT, self::CERTS_DIR),
				\sprintf('chmod 755 %s', self::ACME_WEBROOT),
			],
		));

		foreach ($this->tls_http as $host) {
			$host = \strtolower($host);
			$dir  = self::certDir($host);

			$plan->add(new ProvisionStep(
				self::tlsHttpStepName($host),
				\sprintf('A certificate of its own for %s, proved over HTTP, then the web server reloaded.', $host),
				[
					\sprintf(
						'certbot certonly --webroot -w %s --non-interactive --agree-tos -m %s --keep-until-expiring'
						. ' --cert-name %s --deploy-hook %s -d %s',
						\escapeshellarg(self::ACME_WEBROOT),
						\escapeshellarg($this->tls_email),
						\escapeshellarg($host),
						\escapeshellarg($reload),
						\escapeshellarg($host)
					),
					// Whatever was there before (a certificate given by hand) gives way to certbot's.
					\sprintf(
						'rm -rf %1$s && ln -s %2$s %1$s',
						\escapeshellarg($dir),
						\escapeshellarg('/etc/letsencrypt/live/' . $host)
					),
					$reload,
				],
			));
		}
	}

	/**
	 * One certificate for every domain of `$domains`.
	 */
	private function planSharedTls(ProvisionPlan $plan): void
	{
		$package  = (string) $this->manager->servicePackage('certbot');
		$args     = '';

		foreach ($this->domains as $domain) {
			$args .= ' -d ' . \escapeshellarg($domain);
		}

		if (null !== $this->tls_dns) {
			$plugin      = self::TLS_DNS_PROVIDERS[$this->tls_dns]['plugin'];
			$credentials = self::dnsCredentialsPath($this->tls_dns);

			$plan->add(new ProvisionStep(
				'tls',
				\sprintf(
					'A certificate for %s, proved through %s\'s DNS.',
					\implode(', ', $this->domains),
					$this->tls_dns
				),
				[
					$this->manager->installCommand([$package, (string) $this->manager->servicePackage('certbot-' . $plugin)]),
					// Written before the plan runs, by whoever holds the token: said plainly when not.
					\sprintf(
						'test -s %1$s || { echo "%1$s is missing: it holds the DNS provider\'s API token." >&2; exit 1; }',
						$credentials
					),
					\sprintf(
						'certbot certonly --%s --%s-credentials %s --non-interactive --agree-tos -m %s --cert-name %s%s',
						$plugin,
						$plugin,
						\escapeshellarg($credentials),
						\escapeshellarg($this->tls_email),
						\escapeshellarg(self::certName($this->domains)),
						$args
					),
				],
			));

			return;
		}

		$commands = [$this->manager->installCommand([$package])];

		if ('caddy' === $this->web_server) {
			// certbot has no Caddy plugin: the challenge is answered from the webroot, as a host of
			// its own is, and the certificate is linked where the web server reads it.
			$name       = self::certName($this->domains);
			$reload     = $this->reloadCommand();
			$commands[] = \sprintf('mkdir -p %s %s', self::ACME_WEBROOT, self::CERTS_DIR);
			$commands[] = \sprintf('chmod 755 %s', self::ACME_WEBROOT);
			$commands[] = \sprintf(
				'certbot certonly --webroot -w %s --non-interactive --agree-tos -m %s --keep-until-expiring'
				. ' --cert-name %s --deploy-hook %s%s',
				\escapeshellarg(self::ACME_WEBROOT),
				\escapeshellarg($this->tls_email),
				\escapeshellarg($name),
				\escapeshellarg($reload),
				$args
			);
			$commands[] = \sprintf(
				'rm -rf %1$s && ln -s %2$s %1$s',
				\escapeshellarg(self::certDir($name)),
				\escapeshellarg('/etc/letsencrypt/live/' . $name)
			);
			$commands[] = $reload;
		} else {
			$commands[] = \sprintf(
				'certbot %s --non-interactive --agree-tos -m %s%s',
				'apache' === $this->web_server ? '--apache' : '--nginx',
				\escapeshellarg($this->tls_email),
				$args
			);
		}

		$plan->add(new ProvisionStep(
			'tls',
			\sprintf('A certificate for %s.', \implode(', ', $this->domains)),
			$commands,
		));
	}

	/**
	 * The firewall: SSH, and HTTP/HTTPS when a web server was installed.
	 */
	private function planFirewall(ProvisionPlan $plan): void
	{
		if (!$this->firewall) {
			return;
		}

		$firewall = $this->manager->firewall();
		$package  = (string) $this->manager->servicePackage($firewall);
		$web      = 'none' !== $this->web_server || self::MODE_DOCKER === $this->mode;

		if ('ufw' === $firewall) {
			$commands = [$this->manager->installCommand([$package])];

			// SSH is allowed before anything is denied or enabled: the opposite order locks the
			// operator out of the server they are provisioning.
			$commands[] = \sprintf('ufw allow %d/tcp', $this->ssh_port);

			if ($web) {
				$commands[] = 'ufw allow 80/tcp';
				$commands[] = 'ufw allow 443/tcp';
			}

			$commands[] = 'ufw default deny incoming';
			$commands[] = 'ufw default allow outgoing';
			$commands[] = 'ufw --force enable';
		} else {
			$commands = [
				$this->manager->installCommand([$package]),
				'systemctl enable --now firewalld',
				\sprintf('firewall-cmd --permanent --add-port=%d/tcp', $this->ssh_port),
			];

			if ($web) {
				$commands[] = 'firewall-cmd --permanent --add-service=http';
				$commands[] = 'firewall-cmd --permanent --add-service=https';
			}

			$commands[] = 'firewall-cmd --reload';
		}

		$plan->add(new ProvisionStep(
			'firewall',
			\sprintf(
				'Allow SSH on %d%s through %s, and deny the rest.',
				$this->ssh_port,
				$web ? ', HTTP and HTTPS' : '',
				$firewall
			),
			$commands,
		));
	}
}
