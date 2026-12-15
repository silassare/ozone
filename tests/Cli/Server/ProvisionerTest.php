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

namespace OZONE\Tests\Cli\Server;

use InvalidArgumentException;
use OZONE\Core\Cli\Cmd\DbCmd;
use OZONE\Core\Cli\Server\Enums\PackageManager;
use OZONE\Core\Cli\Server\Interfaces\HostInterface;
use OZONE\Core\Cli\Server\LocalHost;
use OZONE\Core\Cli\Server\Provisioner;
use OZONE\Core\Cli\Server\ProvisionManifest;
use OZONE\Core\Cli\Server\ProvisionPlan;
use OZONE\Core\Cli\Server\ProvisionStep;
use OZONE\Core\Cli\Utils\Requirements;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Testing\Sandbox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Class ProvisionerTest.
 *
 * Building a plan runs nothing, so every distribution's commands can be asserted from one machine.
 * What running a plan does on a real host is `ProvisionRunTest` (group `provision`), which
 * provisions a throwaway container.
 *
 * @internal
 */
#[CoversClass(PackageManager::class)]
#[CoversClass(Provisioner::class)]
#[CoversClass(ProvisionPlan::class)]
#[CoversClass(ProvisionStep::class)]
final class ProvisionerTest extends TestCase
{
	public function testAnUnknownPackageManagerIsRefused(): void
	{
		$this->expectException(InvalidArgumentException::class);

		new Provisioner(PackageManager::UNKNOWN);
	}

	public function testHomebrewIsRefusedAsAServerTarget(): void
	{
		// A Mac is a developer machine: no systemd, no distribution service names. `install`
		// supports Homebrew for getting `oz` onto one; provisioning a server does not.
		self::assertFalse(PackageManager::BREW->isServerTarget());

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessageMatches('~developer machine~');

		new Provisioner(PackageManager::BREW);
	}

	public function testOnlyTheContainerTestedManagersClaimToBeVerified(): void
	{
		// The claim has to match ServerProvisionTest's platform matrix: apt and apk are provisioned
		// for real there, and `oz server provision` warns for anything else.
		self::assertTrue(PackageManager::APT->isVerified());
		self::assertTrue(PackageManager::APK->isVerified());
		self::assertFalse(PackageManager::DNF->isVerified());
		self::assertFalse(PackageManager::PACMAN->isVerified());
	}

	public function testAlpineTakesLibxmlFromThePhpXmlPackage(): void
	{
		// Verified against alpine:3: every extension OZone requires has a php{ver}-* package except
		// libxml, which comes with php{ver}-xml. Asking apk for php84-libxml aborts the install.
		$prefix = PackageManager::alpinePrefix();

		self::assertSame($prefix . '-xml', PackageManager::APK->phpExtensionPackage('libxml'));
		self::assertSame($prefix . '-pdo', PackageManager::APK->phpExtensionPackage('pdo'));
		self::assertSame($prefix . '-json', PackageManager::APK->phpExtensionPackage('json'));

		$command = self::stepCommands(new Provisioner(PackageManager::APK)->plan(), 'php')[0];

		self::assertStringNotContainsString("'" . $prefix . "-libxml'", $command);
		self::assertStringContainsString("'" . $prefix . "-xml'", $command);
	}

	#[DataProvider('provideBadOptionsAreRefusedCases')]
	public function testBadOptionsAreRefused(array $args): void
	{
		$this->expectException(InvalidArgumentException::class);

		new Provisioner(PackageManager::APT, ...$args);
	}

	public static function provideBadOptionsAreRefusedCases(): iterable
	{
		return [
			'mode'           => [['mode' => 'chroot']],
			'web server'     => [['web_server' => 'lighttpd']],
			'database'       => [['database' => 'oracle']],
			'tls no email'   => [['domains' => ['example.com']]],
			'dns unknown'    => [['domains' => ['example.com'], 'tls_email' => 'ops@example.com', 'tls_dns' => 'nowhere']],
			'dns no domain'  => [['tls_email' => 'ops@example.com', 'tls_dns' => 'cloudflare']],
			'wildcard http'  => [['domains' => ['*.example.com'], 'tls_email' => 'ops@example.com']],
			'host wildcard'  => [['tls_http' => ['*.example.com'], 'tls_email' => 'ops@example.com']],
			'host shell'     => [['tls_http' => ['a.example.com;reboot'], 'tls_email' => 'ops@example.com']],
			'host no email'  => [['tls_http' => ['shop.example.com']]],
			'host no server' => [['tls_http' => ['shop.example.com'], 'tls_email' => 'ops@example.com', 'web_server' => 'none']],
			'host docker'    => [['tls_http' => ['shop.example.com'], 'tls_email' => 'ops@example.com', 'mode' => 'docker']],
			'http no server' => [['domains' => ['example.com'], 'tls_email' => 'ops@example.com', 'web_server' => 'none']],
		];
	}

	public function testBarePlanInstallsPhpFpmAndEveryExtensionThatNeedsAPackage(): void
	{
		$plan     = new Provisioner(PackageManager::APT)->plan();
		$commands = $plan->commands();
		$php      = self::stepCommands($plan, 'php');

		self::assertCount(1, $php);
		self::assertStringContainsString("'" . PackageManager::aptPrefix() . "-fpm'", $php[0]);

		foreach (Requirements::extensions() as $extension) {
			$package = PackageManager::APT->phpExtensionPackage($extension);

			if (null === $package) {
				continue;
			}

			self::assertStringContainsString("'" . $package . "'", $php[0], 'ext-' . $extension);
		}

		self::assertSame('apt-get update -qq', $commands[0], 'The index is refreshed first.');
	}

	/**
	 * The failure a real Debian container caught: there are no `-json`, `-pdo`, `-openssl`,
	 * `-posix`, `-fileinfo` or `-libxml` packages -- they are built into the command line package,
	 * and asking apt for them aborts the whole install.
	 */
	#[DataProvider('provideAptNeverAsksForAnExtensionBuiltIntoPhpCases')]
	public function testAptNeverAsksForAnExtensionBuiltIntoPhp(string $extension): void
	{
		self::assertNull(PackageManager::APT->phpExtensionPackage($extension));

		$command = self::stepCommands(new Provisioner(PackageManager::APT)->plan(), 'php')[0];

		self::assertStringNotContainsString("'" . PackageManager::aptPrefix() . '-' . $extension . "'", $command);
	}

	public static function provideAptNeverAsksForAnExtensionBuiltIntoPhpCases(): iterable
	{
		return [
			'pdo'       => ['pdo'],
			'json'      => ['json'],
			'openssl'   => ['openssl'],
			'posix'     => ['posix'],
			'fileinfo'  => ['fileinfo'],
			'libxml'    => ['libxml'],
		];
	}

	public function testAptGroupsTheXmlExtensionsIntoPhpXml(): void
	{
		$prefix = PackageManager::aptPrefix();

		self::assertSame($prefix . '-xml', PackageManager::APT->phpExtensionPackage('simplexml'));

		$command = self::stepCommands(new Provisioner(PackageManager::APT)->plan(), 'php')[0];

		self::assertStringContainsString("'" . $prefix . "-xml'", $command);
		self::assertStringNotContainsString("'" . $prefix . "-simplexml'", $command);
	}

	/**
	 * Debian and Ubuntu get the series named too, not the unversioned meta-package: that one follows
	 * the distribution's default series, and keeps following it after a PHP repository is added.
	 */
	public function testAptPackagesCarryThePhpSeries(): void
	{
		$prefix  = PackageManager::aptPrefix();
		$command = self::stepCommands(new Provisioner(PackageManager::APT)->plan(), 'php')[0];

		self::assertMatchesRegularExpression('~^php\d+\.\d+$~', $prefix);
		self::assertStringContainsString("'" . $prefix . "-cli'", $command);
		self::assertStringContainsString("'" . $prefix . "-fpm'", $command);
		self::assertStringNotContainsString("'php-cli'", $command, 'the unversioned one follows the distribution');
		self::assertStringNotContainsString("'php-fpm'", $command);
	}

	/**
	 * The service is not always the package: Debian names both after the series, Alpine installs
	 * `php85-fpm` and starts `php-fpm85`.
	 */
	public function testThePhpFpmServiceIsNamedAsEachManagerNamesIt(): void
	{
		self::assertSame(PackageManager::aptPrefix() . '-fpm', PackageManager::APT->phpFpmService());
		self::assertSame('php-fpm' . \PHP_MAJOR_VERSION . \PHP_MINOR_VERSION, PackageManager::APK->phpFpmService());
		self::assertSame('php-fpm', PackageManager::DNF->phpFpmService());

		$fpm = PackageManager::APK->phpFpmService();

		self::assertSame(
			[\sprintf('systemctl enable --now \'%s\'', $fpm)],
			self::stepCommands(new Provisioner(PackageManager::APK)->plan(), 'service:' . $fpm)
		);
	}

	/**
	 * Added only for apt, only when the distribution has nothing to offer, and pinned to a digest
	 * rather than trusted for arriving over TLS.
	 */
	public function testThePhpRepositoryIsAddedForAptOnlyAndIsPinned(): void
	{
		$names = self::stepNames(new Provisioner(PackageManager::APT)->plan());

		// Before PHP is installed, since it is where the packages come from.
		$php = \array_search('php', $names, true);

		self::assertIsInt($php);

		// The step before it, read as a slice: the repository is what PHP is installed from.
		self::assertSame(['php:repository', 'php'], \array_slice($names, $php - 1, 2));
		self::assertNotContains('php:repository', self::stepNames(new Provisioner(PackageManager::APK)->plan()));

		$command = self::stepCommands(new Provisioner(PackageManager::APT)->plan(), 'php:repository')[0];

		// Nothing is added when the distribution already carries the series.
		self::assertStringContainsString('apt-cache policy ' . PackageManager::aptPrefix() . '-cli', $command);
		self::assertStringContainsString(Provisioner::PHP_REPO_KEY_SHA256, $command);
		self::assertStringContainsString('sha256sum -c -', $command);
		self::assertStringContainsString('Signed-By: ' . Provisioner::PHP_REPO_KEYRING, $command);
		self::assertStringContainsString('$VERSION_CODENAME', $command);

		// Never the whole trust store: the source trusts that one keyring and nothing else.
		self::assertStringNotContainsString('apt-key', $command);
		self::assertStringNotContainsString('trusted=yes', $command);
	}

	/**
	 * Node only when asked; from NodeSource on apt and dnf, its key pinned like PHP's and preferred
	 * over the distribution's Node; and checked after, whatever installed it.
	 */
	public function testNodeIsInstalledAtTheMajorAskedForAndChecked(): void
	{
		self::assertNotContains('node', self::stepNames(new Provisioner(PackageManager::APT)->plan()));

		$apt   = new Provisioner(PackageManager::APT, node: 22)->plan();
		$names = self::stepNames($apt);
		$node  = \array_search('node', $names, true);

		self::assertIsInt($node);
		self::assertSame(['node:repository', 'node', 'node:version'], \array_slice($names, $node - 1, 3));
		// Before the services start and the firewall closes.
		self::assertLessThan(\array_search('service:' . PackageManager::APT->phpFpmService(), $names, true), $node);

		$repository = \implode("\n", self::stepCommands($apt, 'node:repository'));

		self::assertStringContainsString(Provisioner::NODE_DEB_KEY_SHA256, $repository);
		self::assertStringContainsString('sha256sum -c -', $repository);
		self::assertStringContainsString('https://deb.nodesource.com/node_22.x', $repository);
		self::assertStringContainsString('Signed-By: ' . Provisioner::NODE_DEB_KEYRING, $repository);
		self::assertStringContainsString('Pin: origin deb.nodesource.com', $repository);
		self::assertStringNotContainsString('apt-key', $repository);
		self::assertStringNotContainsString('trusted=yes', $repository);

		$dnf = \implode("\n", self::stepCommands(new Provisioner(PackageManager::DNF, node: 20)->plan(), 'node:repository'));

		self::assertStringContainsString(Provisioner::NODE_RPM_KEY_SHA256, $dnf);
		self::assertStringContainsString('pub_20.x/nodistro', $dnf);
		self::assertStringContainsString('gpgcheck=1', $dnf);

		// Alpine and Arch: the distribution's, and the check says when it is another major.
		$apk = new Provisioner(PackageManager::APK, node: 22)->plan();

		self::assertNotContains('node:repository', self::stepNames($apk));
		self::assertSame(["apk add --no-cache 'nodejs'"], self::stepCommands($apk, 'node'));

		$check = self::stepCommands($apk, 'node:version')[0];

		self::assertStringStartsWith('test "$(node -p \'process.versions.node.split(".")[0]\')" = 22 ||', $check);
		self::assertStringContainsString('Node 22 was asked for', $check);
	}

	public function testNodeIsRefusedWhereItHasNoMeaning(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Node is in the image');

		new Provisioner(PackageManager::APT, Provisioner::MODE_DOCKER, node: 22);
	}

	public function testAlpinePackagesCarryThePhpSeries(): void
	{
		$prefix  = PackageManager::alpinePrefix();
		$command = self::stepCommands(new Provisioner(PackageManager::APK)->plan(), 'php')[0];

		self::assertMatchesRegularExpression('~^php\d{2,3}$~', $prefix);
		self::assertStringContainsString("'" . $prefix . "-fpm'", $command);
		self::assertStringContainsString("'" . $prefix . "-simplexml'", $command);
		self::assertStringNotContainsString("'php-fpm'", $command, 'Alpine ships no unversioned php');
	}

	public function testFedoraPutsPosixInPhpProcess(): void
	{
		self::assertSame('php-process', PackageManager::DNF->phpExtensionPackage('posix'));
		self::assertSame('php-xml', PackageManager::DNF->phpExtensionPackage('simplexml'));
	}

	public function testTheFirewallAllowsSshBeforeEnablingItself(): void
	{
		$commands = self::stepCommands(new Provisioner(PackageManager::APT)->plan(), 'firewall');
		$allow    = self::indexOf($commands, 'ufw allow 22/tcp');
		$enable   = self::indexOf($commands, 'ufw --force enable');
		$deny     = self::indexOf($commands, 'ufw default deny incoming');

		self::assertGreaterThan(-1, $allow);
		self::assertGreaterThan($allow, $deny, 'Denying before allowing SSH locks the operator out.');
		self::assertGreaterThan($deny, $enable);
	}

	public function testTheFirewallIsLastSoItNeverPrecedesTheServices(): void
	{
		$names = self::stepNames(new Provisioner(PackageManager::APT)->plan());

		self::assertSame('firewall', \end($names));
	}

	public function testTheFirewallCanBeLeftAlone(): void
	{
		$plan = new Provisioner(PackageManager::APT, firewall: false)->plan();

		self::assertNotContains('firewall', self::stepNames($plan));
	}

	/**
	 * nginx's brotli module comes with nginx where the distribution packages it, in a step of its
	 * own so an nginx already there gets it too: the sites `oz deploy init` writes compress with it.
	 */
	public function testNginxGetsItsBrotliModuleWhereTheDistributionHasIt(): void
	{
		self::assertSame(
			["DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends 'libnginx-mod-http-brotli-filter'"],
			self::stepCommands(new Provisioner(PackageManager::APT)->plan(), 'web:nginx-brotli')
		);
		self::assertStringContainsString(
			'nginx-mod-http-brotli',
			self::stepCommands(new Provisioner(PackageManager::APK)->plan(), 'web:nginx-brotli')[0]
		);
		self::assertNotContains('web:nginx-brotli', self::stepNames(new Provisioner(PackageManager::DNF)->plan()));
		self::assertNotContains(
			'web:nginx-brotli',
			self::stepNames(new Provisioner(PackageManager::APT, web_server: 'caddy')->plan())
		);
	}

	/**
	 * Apache gets the modules the generated sites use, mod_headers among them, in a step of its own
	 * so an Apache already there gets them too: each distribution as its packaging loads them.
	 */
	public function testApacheGetsTheModulesTheSitesUseAsEachDistributionLoadsThem(): void
	{
		$commands = static fn (PackageManager $manager): array => self::stepCommands(
			new Provisioner($manager, web_server: 'apache')->plan(),
			'web:apache-modules'
		);

		self::assertSame(["a2enmod 'rewrite' 'headers' 'proxy_fcgi'"], $commands(PackageManager::APT));
		// mod_headers is loaded already; mod_proxy_fcgi comes with a package of its own.
		self::assertSame(
			[
				"apk add --no-cache 'apache2-proxy'",
				"sed -i -E 's~^#(LoadModule (rewrite|headers)_module )~\\1~' '/etc/apache2/httpd.conf'",
			],
			$commands(PackageManager::APK)
		);
		self::assertSame(
			["sed -i -E 's~^#(LoadModule (rewrite|headers|proxy_fcgi|proxy)_module )~\\1~' '/etc/httpd/conf/httpd.conf'"],
			$commands(PackageManager::PACMAN)
		);
		// Fedora's httpd loads every one of them.
		self::assertNotContains(
			'web:apache-modules',
			self::stepNames(new Provisioner(PackageManager::DNF, web_server: 'apache')->plan())
		);
		self::assertNotContains('web:apache-modules', self::stepNames(new Provisioner(PackageManager::APT)->plan()));
	}

	public function testNoWebServerMeansNoHttpPorts(): void
	{
		$plan     = new Provisioner(PackageManager::APT, web_server: 'none')->plan();
		$commands = self::stepCommands($plan, 'firewall');

		self::assertNotContains('web:nginx', self::stepNames($plan));
		self::assertNotContains('ufw allow 80/tcp', $commands);
		self::assertContains('ufw allow 22/tcp', $commands);
	}

	public function testSshPortIsHonoured(): void
	{
		$commands = self::stepCommands(new Provisioner(PackageManager::APT, ssh_port: 2222)->plan(), 'firewall');

		self::assertContains('ufw allow 2222/tcp', $commands);
		self::assertNotContains('ufw allow 22/tcp', $commands);
	}

	public function testNoDatabaseByDefaultSoAManagedOneIsNotShadowed(): void
	{
		$names = self::stepNames(new Provisioner(PackageManager::APT)->plan());

		self::assertNotContains('db:mysql', $names);
		self::assertNotContains('db:postgresql', $names);
	}

	public function testEachServiceIsStartedByAStepOfItsOwnSoALaterProvisionStartsWhatItAdds(): void
	{
		$names = self::stepNames(new Provisioner(PackageManager::APT, database: 'postgresql', redis: true)->plan());

		self::assertSame(
			['service:' . PackageManager::APT->phpFpmService(), 'service:nginx', 'service:postgresql', 'service:redis-server'],
			\array_values(\array_filter($names, static fn (string $name): bool => \str_starts_with($name, 'service:')))
		);
	}

	public function testADatabaseGetsItsAdministratorOnceItsServiceRuns(): void
	{
		foreach (['mysql', 'postgresql'] as $database) {
			$names = self::stepNames(new Provisioner(PackageManager::APT, database: $database)->plan());
			$step  = 'db:' . $database . ':admin';

			self::assertContains($step, $names);
			self::assertGreaterThan(
				\array_search('service:' . PackageManager::APT->serviceName($database), $names, true),
				\array_search($step, $names, true)
			);
		}

		self::assertSame([], \array_filter(
			self::stepNames(new Provisioner(PackageManager::APT)->plan()),
			static fn (string $name): bool => \str_ends_with($name, ':admin')
		));
		// Asked for none: the database, and no administrator.
		$names = self::stepNames(new Provisioner(PackageManager::APT, database: 'mysql', db_admin: false)->plan());

		self::assertContains('db:mysql', $names);
		self::assertNotContains('db:mysql:admin', $names);
		// One file each, as a server may hold both.
		self::assertNotSame(Provisioner::dbAdminEnv('mysql'), Provisioner::dbAdminEnv('postgresql'));
	}

	#[DataProvider('provideTheDatabaseAdministratorCases')]
	public function testTheDatabaseAdministratorsPasswordIsDrawnOnTheServerAndKeptInAFileOnly(string $database, string $client): void
	{
		$plan    = new Provisioner(PackageManager::APT, database: $database)->plan();
		$command = self::stepCommands($plan, 'db:' . $database . ':admin')[0];
		$file    = Provisioner::dbAdminEnv($database);
		$lines   = \explode(\PHP_EOL, $command);

		// Stops at the first failure, before the file is written, and the file is root's alone.
		self::assertSame('set -e', $lines[0]);
		self::assertSame('umask 077', $lines[1]);
		self::assertStringContainsString('/dev/urandom', $command);
		self::assertStringContainsString($client, $command);
		// The password reaches the client through a here-document, never as an argument.
		self::assertStringContainsString('<<SQL', $command);
		self::assertStringContainsString(\sprintf('%s=%s', DbCmd::ADMIN_USER, Provisioner::DB_ADMIN_USER), $command);
		self::assertStringContainsString(DbCmd::ADMIN_PASS . '=%s', $command);
		self::assertStringEndsWith('mv ' . $file . '.new ' . $file, $command);
	}

	public static function provideTheDatabaseAdministratorCases(): iterable
	{
		return [
			'mysql'      => ['mysql', 'mysql --protocol=socket -u root <<SQL'],
			'postgresql' => ['postgresql', "su postgres -s /bin/sh -c 'psql"],
		];
	}

	#[DataProvider('provideDatabasePackagePerManagerCases')]
	public function testDatabasePackagePerManager(PackageManager $manager, string $database, string $package): void
	{
		$commands = self::stepCommands(
			new Provisioner($manager, database: $database)->plan(),
			'db:' . $database
		);

		self::assertStringContainsString("'" . $package . "'", $commands[0]);
	}

	#[DataProvider('provideDatabaseServiceAndDriverCases')]
	public function testADatabaseIsStartedByItsServiceNameWithPhpsDriverForIt(
		PackageManager $manager,
		string $database,
		string $service,
		?string $driver
	): void {
		$plan = new Provisioner($manager, database: $database)->plan();

		self::assertSame(
			[\sprintf('systemctl enable --now \'%s\'', $service)],
			self::stepCommands($plan, 'service:' . $service)
		);

		$install = self::stepCommands($plan, 'db:' . $database)[0];

		if (null === $driver) {
			self::assertStringNotContainsString('pdo', $install);
		} else {
			self::assertStringContainsString("'" . $driver . "'", $install);
		}
	}

	public static function provideDatabaseServiceAndDriverCases(): iterable
	{
		$apt = PackageManager::aptPrefix();
		$apk = PackageManager::alpinePrefix();

		return [
			'apt mysql'         => [PackageManager::APT, 'mysql', 'mariadb', $apt . '-mysql'],
			'apt postgresql'    => [PackageManager::APT, 'postgresql', 'postgresql', $apt . '-pgsql'],
			'dnf mysql'         => [PackageManager::DNF, 'mysql', 'mariadb', 'php-mysqlnd'],
			'dnf postgresql'    => [PackageManager::DNF, 'postgresql', 'postgresql', 'php-pgsql'],
			'pacman mysql'      => [PackageManager::PACMAN, 'mysql', 'mariadb', null],
			'pacman postgresql' => [PackageManager::PACMAN, 'postgresql', 'postgresql', 'php-pgsql'],
			'apk mysql'         => [PackageManager::APK, 'mysql', 'mariadb', $apk . '-pdo_mysql'],
			'apk postgresql'    => [PackageManager::APK, 'postgresql', 'postgresql', $apk . '-pdo_pgsql'],
		];
	}

	public function testFedorasPostgresqlGetsItsDataDirectoryOnceBeforeItStarts(): void
	{
		$commands = self::stepCommands(new Provisioner(PackageManager::DNF, database: 'postgresql')->plan(), 'db:postgresql');

		self::assertSame('test -f /var/lib/pgsql/data/PG_VERSION || postgresql-setup --initdb', $commands[1]);
		self::assertCount(1, self::stepCommands(new Provisioner(PackageManager::APT, database: 'postgresql')->plan(), 'db:postgresql'));
	}

	public static function provideDatabasePackagePerManagerCases(): iterable
	{
		return [
			'apt mysql'         => [PackageManager::APT, 'mysql', 'mariadb-server'],
			'apt postgresql'    => [PackageManager::APT, 'postgresql', 'postgresql'],
			'dnf mysql'         => [PackageManager::DNF, 'mysql', 'mariadb-server'],
			'dnf postgresql'    => [PackageManager::DNF, 'postgresql', 'postgresql-server'],
			'pacman mysql'      => [PackageManager::PACMAN, 'mysql', 'mariadb'],
			'apk postgresql'    => [PackageManager::APK, 'postgresql', 'postgresql'],
		];
	}

	public function testThePhpInstalledIsCheckedAgainstWhatOZoneNeeds(): void
	{
		$names = self::stepNames(new Provisioner(PackageManager::APT)->plan());

		// Right after PHP is installed, before anything is built on it.
		self::assertSame('php:version', $names[\array_search('php', $names, true) + 1]);

		$apt    = self::stepCommands(new Provisioner(PackageManager::APT)->plan(), 'php:version')[0];
		$alpine = self::stepCommands(new Provisioner(PackageManager::APK)->plan(), 'php:version')[0];

		self::assertStringStartsWith(
			PackageManager::aptPrefix()
				. " -r 'exit(version_compare(PHP_VERSION, \$argv[1], \">=\") ? 0 : 1);' 8.5",
			$apt
		);
		self::assertStringContainsString('OZone needs PHP 8.5 or newer', $apt);
		self::assertStringStartsWith(PackageManager::alpinePrefix() . ' -r ', $alpine);

		// Which needs the command line: Alpine's FPM package does not bring it.
		self::assertStringContainsString(
			"'" . PackageManager::alpinePrefix() . "'",
			self::stepCommands(new Provisioner(PackageManager::APK)->plan(), 'php')[0]
		);
	}

	public function testDockerModeInstallsOnlyDockerAndTheFirewall(): void
	{
		$names = self::stepNames(new Provisioner(PackageManager::APT, mode: Provisioner::MODE_DOCKER)->plan());

		self::assertSame(['packages:refresh', 'docker', 'service:docker', 'firewall'], $names);
	}

	public function testDockerModeStillOpensTheHttpPorts(): void
	{
		$commands = self::stepCommands(
			new Provisioner(PackageManager::APT, mode: Provisioner::MODE_DOCKER)->plan(),
			'firewall'
		);

		self::assertContains('ufw allow 443/tcp', $commands);
	}

	public function testTlsIsSkippedWithoutADomain(): void
	{
		self::assertNotContains('tls', self::stepNames(new Provisioner(PackageManager::APT)->plan()));
	}

	public function testTlsRequestsEveryDomainOnce(): void
	{
		$plan = new Provisioner(
			PackageManager::APT,
			domains: ['example.com', 'www.example.com'],
			tls_email: 'ops@example.com'
		)->plan();

		$commands = self::stepCommands($plan, 'tls');
		$certbot  = \end($commands);

		self::assertStringContainsString('--nginx', $certbot);
		self::assertStringContainsString("-d 'example.com'", $certbot);
		self::assertStringContainsString("-d 'www.example.com'", $certbot);
		self::assertStringContainsString("-m 'ops@example.com'", $certbot);
	}

	public function testTlsUsesTheApachePluginForApache(): void
	{
		$plan = new Provisioner(
			PackageManager::APT,
			web_server: 'apache',
			domains: ['example.com'],
			tls_email: 'ops@example.com'
		)->plan();

		$command = \array_last(self::stepCommands($plan, 'tls'));

		self::assertNotNull($command);
		self::assertStringContainsString('--apache', $command);
	}

	public function testWithoutAWebServerDomainsAreStillProvedThroughDns(): void
	{
		$plan = new Provisioner(
			PackageManager::APT,
			web_server: 'none',
			domains: ['example.com'],
			tls_email: 'ops@example.com',
			tls_dns: 'cloudflare'
		)->plan();

		$certbot = \array_last(self::stepCommands($plan, 'tls'));

		self::assertNotNull($certbot);
		self::assertStringStartsWith('certbot certonly --dns-cloudflare', $certbot);
	}

	public function testCaddyIsProvedThroughTheWebrootSinceCertbotHasNoPluginForIt(): void
	{
		$plan = new Provisioner(
			PackageManager::APT,
			web_server: 'caddy',
			domains: ['example.com', 'www.example.com'],
			tls_email: 'ops@example.com'
		)->plan();

		$commands = self::stepCommands($plan, 'tls');
		$certbot  = '';

		foreach ($commands as $command) {
			self::assertStringNotContainsString('--nginx', $command);
			self::assertStringNotContainsString('--apache', $command);

			if (\str_starts_with($command, 'certbot')) {
				$certbot = $command;
			}
		}

		self::assertStringStartsWith('certbot certonly --webroot', $certbot);
		self::assertStringContainsString("-w '" . Provisioner::ACME_WEBROOT . "'", $certbot);
		self::assertStringContainsString("--cert-name 'example.com'", $certbot);
		self::assertStringContainsString("-d 'example.com'", $certbot);
		self::assertStringContainsString("-d 'www.example.com'", $certbot);
		self::assertContains(
			"rm -rf '/etc/ozone/certs/example.com' && ln -s '/etc/letsencrypt/live/example.com' '/etc/ozone/certs/example.com'",
			$commands
		);
		self::assertSame("systemctl reload 'caddy'", \array_last($commands));
	}

	public function testAWildcardIsProvedThroughTheDnsProviderWithItsPluginAndCredentials(): void
	{
		$plan = new Provisioner(
			PackageManager::APT,
			domains: ['*.dev.example.com'],
			tls_email: 'ops@example.com',
			tls_dns: 'cloudflare'
		)->plan();

		$commands = self::stepCommands($plan, 'tls');
		$certbot  = (string) \array_last($commands);
		$file     = Provisioner::dnsCredentialsPath('cloudflare');

		self::assertStringContainsString('python3-certbot-dns-cloudflare', $commands[0]);
		self::assertStringContainsString('test -s ' . $file, $commands[1]);
		self::assertStringContainsString('certbot certonly --dns-cloudflare', $certbot);
		self::assertStringContainsString("--dns-cloudflare-credentials '" . $file . "'", $certbot);
		self::assertStringContainsString("--cert-name 'dev.example.com'", $certbot);
		self::assertStringContainsString("-d '*.dev.example.com'", $certbot);
		self::assertStringNotContainsString('--nginx', $certbot);
	}

	public function testAWildcardByDnsAndHostsOfTheirOwnOverHttpAreAskedInOnePreparation(): void
	{
		$plan = new Provisioner(
			PackageManager::APT,
			domains: ['*.crm.example.com'],
			tls_email: 'ops@example.com',
			tls_dns: 'cloudflare',
			tls_http: ['shop.example.org', 'www.example.net'],
		)->plan();

		$names = self::stepNames($plan);

		// The wildcard keeps its one step; each host gets its own, so one host that cannot be
		// proved fails alone.
		self::assertContains('tls', $names);
		self::assertContains('tls:http', $names);
		self::assertContains(Provisioner::tlsHttpStepName('shop.example.org'), $names);
		self::assertContains(Provisioner::tlsHttpStepName('www.example.net'), $names);
		self::assertLessThan(
			\array_search(Provisioner::tlsHttpStepName('shop.example.org'), $names, true),
			\array_search('tls:http', $names, true)
		);

		$wildcard = (string) \array_last(self::stepCommands($plan, 'tls'));

		self::assertStringContainsString("-d '*.crm.example.com'", $wildcard);
		self::assertStringNotContainsString('shop.example.org', $wildcard);

		[$certbot, $link, $reload] = self::stepCommands($plan, Provisioner::tlsHttpStepName('shop.example.org'));

		self::assertStringStartsWith('certbot certonly --webroot', $certbot);
		self::assertStringContainsString("-w '" . Provisioner::ACME_WEBROOT . "'", $certbot);
		self::assertStringContainsString("--cert-name 'shop.example.org'", $certbot);
		self::assertStringContainsString("-d 'shop.example.org'", $certbot);
		self::assertStringNotContainsString('www.example.net', $certbot);
		// A renewal reloads the web server too: the hook is saved with the certificate.
		self::assertStringContainsString("--deploy-hook 'systemctl reload '\\''nginx'\\'''", $certbot);
		self::assertStringNotContainsString('--nginx', $certbot);
		self::assertSame(
			"rm -rf '/etc/ozone/certs/shop.example.org' && ln -s '/etc/letsencrypt/live/shop.example.org'"
				. " '/etc/ozone/certs/shop.example.org'",
			$link
		);
		self::assertSame("systemctl reload 'nginx'", $reload);
	}

	#[DataProvider('provideAHostOverHttpReloadsTheWebServerItRunsCases')]
	public function testAHostOverHttpReloadsTheWebServerItRuns(PackageManager $manager, string $web, string $service): void
	{
		$provisioner = new Provisioner($manager, web_server: $web, tls_email: 'ops@example.com', tls_http: ['a.example.com']);
		$commands    = self::stepCommands($provisioner->tlsPlan(), Provisioner::tlsHttpStepName('a.example.com'));

		self::assertSame(\sprintf("systemctl reload '%s'", $service), \array_last($commands));
		self::assertStringStartsWith('certbot certonly --webroot', $commands[0]);
	}

	public static function provideAHostOverHttpReloadsTheWebServerItRunsCases(): iterable
	{
		return [
			'nginx'         => [PackageManager::APT, 'nginx', 'nginx'],
			'apache debian' => [PackageManager::APT, 'apache', 'apache2'],
			'apache fedora' => [PackageManager::DNF, 'apache', 'httpd'],
			'caddy'         => [PackageManager::APT, 'caddy', 'caddy'],
		];
	}

	public function testTheCertificateStepsAloneAreWhatAPreparedServerIsAsked(): void
	{
		$plan = new Provisioner(PackageManager::APT, tls_email: 'ops@example.com', tls_http: ['a.example.com'])
			->tlsPlan();

		self::assertSame(['tls:http', 'tls:http:a.example.com'], self::stepNames($plan));
	}

	public function testAForgottenStepIsAppliedAgain(): void
	{
		$dir      = \sys_get_temp_dir() . '/oz_plan_forget_' . \bin2hex(\random_bytes(4));
		$manifest = ProvisionManifest::load($dir . '/provision.json');
		$step     = new ProvisionStep('tls:http:a.example.com', 'A certificate.', ['true']);

		try {
			$manifest->record($step, $step->commands)->save();

			self::assertTrue(ProvisionManifest::load($dir . '/provision.json')->has($step->name));

			$manifest->forget($step->name)->save();

			self::assertFalse(ProvisionManifest::load($dir . '/provision.json')->has($step->name));
		} finally {
			Sandbox::remove($dir);
		}
	}

	public function testTheDnsCredentialsHoldTheTokenOnOneLineAndRefuseAnythingElse(): void
	{
		self::assertSame(
			'dns_cloudflare_api_token = abc123' . \PHP_EOL,
			Provisioner::dnsCredentials('cloudflare', " abc123\n")
		);

		$this->expectException(InvalidArgumentException::class);

		Provisioner::dnsCredentials('cloudflare', "abc\ndns_cloudflare_email = x");
	}

	public function testFedoraUsesFirewalldAndHttpd(): void
	{
		$plan  = new Provisioner(PackageManager::DNF, web_server: 'apache')->plan();
		$fw    = self::stepCommands($plan, 'firewall');
		$web   = self::stepCommands($plan, 'web:apache');

		self::assertStringContainsString("'httpd'", $web[0]);
		self::assertContains('firewall-cmd --reload', $fw);
		self::assertContains('firewall-cmd --permanent --add-port=22/tcp', $fw);
	}

	public function testAlpineAndArchGetTheirOwnCommands(): void
	{
		self::assertStringStartsWith(
			'apk add --no-cache',
			self::stepCommands(new Provisioner(PackageManager::APK)->plan(), 'php')[0]
		);
		self::assertStringStartsWith(
			'pacman -S --needed --noconfirm',
			self::stepCommands(new Provisioner(PackageManager::PACMAN)->plan(), 'php')[0]
		);
	}

	public function testPacmanFoldsBuiltInExtensionsIntoThePhpPackage(): void
	{
		// Arch ships pdo, json, posix and friends inside `php`; asking for `php-pdo` fails.
		$command = self::stepCommands(new Provisioner(PackageManager::PACMAN)->plan(), 'php')[0];

		self::assertStringNotContainsString("'php-pdo'", $command);
		self::assertNull(PackageManager::PACMAN->phpExtensionPackage('pdo'));
	}

	public function testNoCommandIsEverInteractive(): void
	{
		foreach ([PackageManager::APT, PackageManager::DNF, PackageManager::PACMAN, PackageManager::APK] as $manager) {
			$plan = new Provisioner(
				$manager,
				database: 'mysql',
				redis: true,
				domains: ['example.com'],
				tls_email: 'ops@example.com'
			)->plan();

			// Only the package manager's own commands: `firewall-cmd --add-port` is not an install.
			$prefix = \explode(' ', \ltrim($manager->installCommand(['probe']), 'DEBIAN_FRONTEND=noninteractive '))[0];

			foreach ($plan->commands() as $command) {
				if (!\str_contains($command, $prefix . ' install') && !\str_contains($command, $prefix . ' add')) {
					continue;
				}

				self::assertMatchesRegularExpression(
					'~(-y|--noconfirm|--no-cache|--non-interactive)~',
					$command,
					$command
				);
			}
		}
	}

	public function testAStepRunsUnderItsOwnBoundAndFailsAsThatStepWhenItRunsOut(): void
	{
		$dir      = \sys_get_temp_dir() . '/oz_plan_timeout_' . \bin2hex(\random_bytes(4));
		$manifest = ProvisionManifest::load($dir . '/provision.json');
		$plan     = new ProvisionPlan();

		$plan->add(new ProvisionStep('quick', 'Well within its own bound.', ['echo quick'], timeout: 30.0));
		$plan->add(new ProvisionStep('stuck', 'Longer than it is given.', ['echo begun; sleep 5'], timeout: 0.3));
		$plan->add(new ProvisionStep('after', 'Never reached.', ['echo after']));

		try {
			$plan->run(new LocalHost(), $manifest);

			self::fail('A step that outlives its bound must stop the run.');
		} catch (RuntimeException $e) {
			$data = $e->getData(true);

			// The step, not the process: which one was cut is the whole question for an operator.
			self::assertStringContainsString('"stuck"', $e->getMessage());
			self::assertStringContainsString('time ran out', $e->getMessage());
			self::assertSame('stuck', $data['_step']);
			self::assertSame(HostInterface::TIMED_OUT, $data['_code']);
			self::assertSame(0.3, $data['_timeout']);
			self::assertStringContainsString('begun', $data['_output']);
		} finally {
			Sandbox::remove($dir);
		}

		// The step before it ran under a bound of its own and is recorded; the one after never ran.
		self::assertSame(['quick'], $manifest->steps());
	}

	/**
	 * @return list<string>
	 */
	private static function stepNames(ProvisionPlan $plan): array
	{
		return \array_map(static fn ($step): string => $step->name, $plan->steps());
	}

	/**
	 * @return list<string>
	 */
	private static function stepCommands(ProvisionPlan $plan, string $name): array
	{
		foreach ($plan->steps() as $step) {
			if ($step->name === $name) {
				return $step->commands;
			}
		}

		self::fail(\sprintf('No step "%s" in the plan (%s).', $name, \implode(', ', self::stepNames($plan))));
	}

	/**
	 * @param list<string> $commands
	 */
	private static function indexOf(array $commands, string $command): int
	{
		$index = \array_search($command, $commands, true);

		return false === $index ? -1 : (int) $index;
	}
}
