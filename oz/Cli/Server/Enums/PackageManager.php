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

namespace OZONE\Core\Cli\Server\Enums;

use OZONE\Core\Cli\Server\Interfaces\HostInterface;
use OZONE\Core\Cli\Server\LocalHost;

/**
 * Enum PackageManager.
 *
 * The package managers `oz server provision` knows how to drive, and the package names each one
 * uses for what a server needs. Everything here is a pure mapping, so a plan can be built and
 * asserted on any machine, whatever it actually runs.
 */
enum PackageManager: string
{
	case APT     = 'apt';
	case APK     = 'apk';
	case DNF     = 'dnf';
	case PACMAN  = 'pacman';
	case BREW    = 'brew';
	case UNKNOWN = 'unknown';

	/**
	 * The manager of a host, from the binaries it has: this machine by default.
	 */
	public static function detect(?HostInterface $host = null): self
	{
		$host ??= new LocalHost();

		foreach (
			[
				'apt-get' => self::APT,
				'apk'     => self::APK,
				'dnf'     => self::DNF,
				'pacman'  => self::PACMAN,
				'brew'    => self::BREW,
			] as $binary => $manager
		) {
			if ($host->hasBinary($binary)) {
				return $manager;
			}
		}

		return self::UNKNOWN;
	}

	/**
	 * The command that refreshes the package index, or null when the manager needs none.
	 */
	public function refreshCommand(): ?string
	{
		return match ($this) {
			self::APT                              => 'apt-get update -qq',
			self::APK                              => 'apk update --quiet',
			self::BREW                             => 'brew update',
			self::DNF, self::PACMAN, self::UNKNOWN => null,
		};
	}

	/**
	 * The command that installs packages, without prompting.
	 *
	 * @param list<string> $packages
	 */
	public function installCommand(array $packages): string
	{
		\sort($packages);

		$list = \implode(' ', \array_map('escapeshellarg', $packages));

		return match ($this) {
			self::APT    => 'DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends ' . $list,
			self::APK    => 'apk add --no-cache ' . $list,
			self::DNF    => 'dnf install -y ' . $list,
			self::PACMAN => 'pacman -S --needed --noconfirm ' . $list,
			self::BREW   => 'brew install ' . $list,
			// Never reached: a plan for an unknown manager is refused before it is built.
			self::UNKNOWN => 'false # no supported package manager: install ' . $list,
		};
	}

	/**
	 * The package providing a PHP extension, or null when the distribution builds it into PHP.
	 *
	 * Most of what OZone requires is compiled into the base PHP package on most distributions:
	 * asking for `php-json` or `php-pdo` on Debian fails, because no such package exists. Returning
	 * null for those is what keeps a plan installable.
	 *
	 * Verified against Debian 13 and Alpine 3 (see `ServerProvisionTest`); the Fedora and Arch maps
	 * follow their documented package splits but are not yet covered by a container run.
	 */
	public function phpExtensionPackage(string $extension): ?string
	{
		return match ($this) {
			// Debian and Ubuntu: pdo, json, openssl, posix, fileinfo and libxml are in the command
			// line package; the XML extensions come together in one `-xml` package.
			self::APT => match ($extension) {
				'pdo', 'json', 'openssl', 'posix', 'fileinfo', 'libxml' => null,
				'simplexml', 'dom', 'xml'                               => self::aptPrefix() . '-xml',
				// Each database's drivers come in one package named after the database.
				'pdo_mysql'                                             => self::aptPrefix() . '-mysql',
				'pdo_pgsql'                                             => self::aptPrefix() . '-pgsql',
				default                                                 => self::aptPrefix() . '-' . $extension,
			},
			// Fedora: posix lives in php-process, the XML extensions in php-xml, and the rest of
			// what OZone needs is in php-common.
			self::DNF => match ($extension) {
				'json', 'openssl', 'fileinfo'       => null,
				'posix'                             => 'php-process',
				'simplexml', 'dom', 'xml', 'libxml' => 'php-xml',
				'pdo_mysql'                         => 'php-mysqlnd',
				'pdo_pgsql'                         => 'php-pgsql',
				default                             => 'php-' . $extension,
			},
			// Arch ships one `php` package with almost everything built in.
			self::PACMAN => \in_array(
				$extension,
				[
					'pdo', 'json', 'posix', 'libxml', 'simplexml', 'dom', 'xml',
					'fileinfo', 'openssl', 'mbstring', 'bcmath', 'pdo_mysql',
				],
				true
			) ? null : ('pdo_pgsql' === $extension ? 'php-pgsql' : 'php-' . $extension),
			// Alpine names every extension after the PHP series it belongs to. `libxml` is the one
			// with no package of its own: it comes with `php{ver}-xml` (verified against alpine:3).
			self::APK => self::alpinePrefix() . '-' . ('libxml' === $extension ? 'xml' : $extension),
			// Homebrew ships one `php` formula with everything built in.
			self::BREW    => null,
			self::UNKNOWN => 'php-' . $extension,
		};
	}

	/**
	 * The Alpine package prefix for the running PHP series, e.g. `php84`.
	 *
	 * Alpine has no unversioned `php` package; the series of the PHP running `oz` is the one the
	 * host is expected to keep.
	 */
	public static function alpinePrefix(): string
	{
		return 'php' . \PHP_MAJOR_VERSION . \PHP_MINOR_VERSION;
	}

	/**
	 * The APT package prefix for the running PHP series, e.g. `php8.5`.
	 *
	 * Versioned deliberately. The unversioned meta-package follows the distribution's default
	 * series, which on a distribution that has not caught up is older than OZone's minimum -- and
	 * stays older once a PHP repository is added, because that repository's own meta-package tracks
	 * the same default: on Debian 13 with deb.sury.org, `php-cli` is 8.4 while `php8.5-cli` is 8.5.
	 * Naming the series is what makes the install deterministic.
	 */
	public static function aptPrefix(): string
	{
		return 'php' . \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION;
	}

	/**
	 * The PHP command line binary the packages install: Alpine's carries the series (`php84`).
	 */
	public function phpBinary(): string
	{
		return match ($this) {
			self::APK => self::alpinePrefix(),
			self::APT => self::aptPrefix(),
			default   => 'php',
		};
	}

	/**
	 * The package providing PHP's command line, which `oz`, its cron and its workers run on: Alpine's
	 * PHP-FPM package does not bring it.
	 */
	public function phpCliPackage(): string
	{
		return match ($this) {
			self::APT                           => self::aptPrefix() . '-cli',
			self::DNF, self::UNKNOWN            => 'php-cli',
			self::APK                           => self::alpinePrefix(),
			// One package with everything.
			self::PACMAN, self::BREW            => 'php',
		};
	}

	/**
	 * The package providing PHP-FPM.
	 */
	public function phpFpmPackage(): string
	{
		return match ($this) {
			self::APT                                => self::aptPrefix() . '-fpm',
			self::DNF, self::PACMAN, self::UNKNOWN   => 'php-fpm',
			self::APK                                => self::alpinePrefix() . '-fpm',
			// Homebrew's `php` formula includes php-fpm.
			self::BREW                               => 'php',
		};
	}

	/**
	 * Where PHP-FPM reads its pools from, for the series {@see self::phpFpmPackage()} installs; null
	 * where this manager's layout is not one OZone installs into.
	 */
	public function phpFpmPoolDir(): ?string
	{
		return match ($this) {
			self::APT => '/etc/php/' . \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION . '/fpm/pool.d',
			self::APK => '/etc/' . self::alpinePrefix() . '/php-fpm.d',
			default   => null,
		};
	}

	/**
	 * Where PHP-FPM reads extra `.ini` files from, as {@see self::phpFpmPoolDir()}.
	 */
	public function phpFpmIniDir(): ?string
	{
		return match ($this) {
			self::APT => '/etc/php/' . \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION . '/fpm/conf.d',
			self::APK => '/etc/' . self::alpinePrefix() . '/conf.d',
			default   => null,
		};
	}

	/**
	 * The service name of PHP-FPM, which is not always its package name.
	 *
	 * Debian and Ubuntu name both after the series (`php8.5-fpm`); Alpine installs the package
	 * `php85-fpm` but its init script is `php-fpm85`, the other way round. Verified against
	 * alpine:3 and a sury `php8.5-fpm` package (`usr/lib/systemd/system/php8.5-fpm.service`).
	 */
	public function phpFpmService(): string
	{
		return match ($this) {
			self::APT                              => self::aptPrefix() . '-fpm',
			self::APK                              => 'php-fpm' . \PHP_MAJOR_VERSION . \PHP_MINOR_VERSION,
			self::DNF, self::PACMAN, self::UNKNOWN => 'php-fpm',
			self::BREW                             => 'php',
		};
	}

	/**
	 * The package providing a service, or null when this manager does not ship it under a known name.
	 */
	public function servicePackage(string $service): ?string
	{
		return match ($service) {
			'nginx'      => 'nginx',
			'apache'     => match ($this) {
				self::APT, self::APK, self::UNKNOWN => 'apache2',
				self::DNF                           => 'httpd',
				self::PACMAN                        => 'apache',
				self::BREW                          => 'httpd',
			},
			'caddy'      => 'caddy',
			'mysql'      => match ($this) {
				self::APT, self::DNF, self::UNKNOWN => 'mariadb-server',
				self::PACMAN, self::APK, self::BREW => 'mariadb',
			},
			'postgresql' => match ($this) {
				self::DNF                                                      => 'postgresql-server',
				self::APT, self::PACMAN, self::APK, self::BREW, self::UNKNOWN  => 'postgresql',
			},
			'redis'      => match ($this) {
				self::APT                                                     => 'redis-server',
				self::DNF, self::PACMAN, self::APK, self::BREW, self::UNKNOWN => 'redis',
			},
			'certbot'    => 'certbot',
			// certbot's DNS plugins, named `python3-` where Python's packages are.
			'certbot-dns-cloudflare' => match ($this) {
				self::APT, self::DNF, self::UNKNOWN => 'python3-certbot-dns-cloudflare',
				self::PACMAN, self::APK, self::BREW => 'certbot-dns-cloudflare',
			},
			'ufw'        => 'ufw',
			'firewalld'  => 'firewalld',
			default      => null,
		};
	}

	/**
	 * The packages of nginx's brotli module (`ngx_brotli`), which the distribution's nginx loads once
	 * installed (Debian's `modules-enabled/`, Alpine's `modules/`); empty where this manager has none
	 * known, and a project's sites are then generated with `oz deploy init --no-brotli`.
	 *
	 * @return list<string>
	 */
	public function nginxBrotliPackages(): array
	{
		return match ($this) {
			self::APT => ['libnginx-mod-http-brotli-filter'],
			self::APK => ['nginx-mod-http-brotli'],
			default   => [],
		};
	}

	/**
	 * The commands loading Apache's modules `$modules` (as `a2enmod` names them: `rewrite`,
	 * `headers`, `proxy_fcgi`), where the distribution's Apache does not load them; idempotent.
	 *
	 * - Debian: `a2enmod`, which enables `proxy` with `proxy_fcgi`.
	 * - Alpine: mod_proxy and mod_proxy_fcgi come with `apache2-proxy`, whose `conf.d/proxy.conf` loads
	 *   them; the others are commented out `LoadModule` lines of `/etc/apache2/httpd.conf`.
	 * - Arch: commented out `LoadModule` lines of `/etc/httpd/conf/httpd.conf`, mod_proxy among them.
	 * - Fedora: none, its `conf.modules.d/` loads them all (`00-base.conf`, `00-proxy.conf`).
	 *
	 * Empty where nothing is needed or nothing is known (Homebrew, an unknown manager).
	 *
	 * @param list<string> $modules
	 *
	 * @return list<string>
	 */
	public function apacheModulesCommands(array $modules): array
	{
		$uncomment = static function (string $conf, array $modules): string {
			$names = \implode('|', \array_map(static fn (string $m): string => \preg_quote($m, '~'), $modules));

			return \sprintf(
				"sed -i -E 's~^#(LoadModule (%s)_module )~\\1~' %s",
				$names,
				\escapeshellarg($conf)
			);
		};

		return match ($this) {
			self::APT    => ['a2enmod ' . \implode(' ', \array_map(\escapeshellarg(...), $modules))],
			self::APK    => \in_array('proxy_fcgi', $modules, true)
				? [
					$this->installCommand(['apache2-proxy']),
					$uncomment('/etc/apache2/httpd.conf', \array_values(\array_diff($modules, ['proxy_fcgi']))),
				]
				: [$uncomment('/etc/apache2/httpd.conf', $modules)],
			self::PACMAN => [$uncomment(
				'/etc/httpd/conf/httpd.conf',
				\in_array('proxy_fcgi', $modules, true) ? [...$modules, 'proxy'] : $modules
			)],
			default      => [],
		};
	}

	/**
	 * The name a service is started by, which is not always its package's
	 * ({@see self::servicePackage()}).
	 *
	 * MariaDB is installed as `mariadb-server` on Debian and Fedora and runs as `mariadb` everywhere
	 * (Debian 13 ships `mariadb.service` and `/etc/init.d/mariadb`, no unit named after the package);
	 * Fedora's `postgresql-server` runs as `postgresql`. The rest are named as their package.
	 */
	public function serviceName(string $service): ?string
	{
		return match ($service) {
			'mysql'      => 'mariadb',
			'postgresql' => 'postgresql',
			default      => $this->servicePackage($service),
		};
	}

	/**
	 * The firewall this manager's distributions ship by default.
	 */
	public function firewall(): string
	{
		return match ($this) {
			self::APT, self::PACMAN, self::APK, self::BREW => 'ufw',
			self::DNF, self::UNKNOWN                       => 'firewalld',
		};
	}

	/**
	 * Whether `oz server provision` is covered by the container test matrix for this manager.
	 *
	 * apt and apk are provisioned for real by `ServerProvisionTest`. The others are written from
	 * their documented package splits and never run -- and the apt map was wrong in exactly that way
	 * (`php-json` and `php-pdo` are not Debian packages) until a real container caught it, so the
	 * command warns rather than pretending.
	 */
	public function isVerified(): bool
	{
		return self::APT === $this || self::APK === $this;
	}

	/**
	 * Whether this manager belongs to a machine one provisions as a server.
	 *
	 * Homebrew is a developer machine: no systemd, no distribution service names, and nobody serves
	 * production from it. `install` supports it for getting `oz` onto a Mac; provisioning does not.
	 */
	public function isServerTarget(): bool
	{
		return self::BREW !== $this && self::UNKNOWN !== $this;
	}
}
