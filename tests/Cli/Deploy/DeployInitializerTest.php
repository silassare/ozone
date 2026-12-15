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

namespace OZONE\Tests\Cli\Deploy;

use InvalidArgumentException;
use OZONE\Core\App\Settings;
use OZONE\Core\Cli\Deploy\CiCheckStep;
use OZONE\Core\Cli\Deploy\DeployFile;
use OZONE\Core\Cli\Deploy\DeployInitializer;
use OZONE\Core\Cli\Deploy\DeployPlan;
use OZONE\Core\Cli\Deploy\DeployTemplates;
use OZONE\Core\Cli\Deploy\Events\CiCheckStepsCollect;
use OZONE\Core\Cli\Deploy\Events\PublicPrefixesCollect;
use OZONE\Core\Cli\Server\Provisioner;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Programs\Enums\ProgramMode;
use OZONE\Core\Programs\Program;
use OZONE\Tests\Support\ExecutableTree;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Class DeployInitializerTest.
 *
 * Building a plan writes nothing, so what it would generate is asserted here. `DeployInitTest`
 * (integration) then runs the command in a real project and reads the files it writes; no web
 * server reads them there, so an nginx file is checked as text, never by `nginx -t`.
 *
 * @internal
 */
#[CoversClass(DeployFile::class)]
#[CoversClass(DeployInitializer::class)]
#[CoversClass(DeployPlan::class)]
#[CoversClass(DeployTemplates::class)]
final class DeployInitializerTest extends TestCase
{
	private ?string $taking = null;

	#[Override]
	protected function tearDown(): void
	{
		if (null !== $this->taking) {
			Settings::unset('oz.domains', 'OZ_CUSTOM_DOMAINS_ENABLED', app()->getScope($this->taking));
			$this->taking = null;
		}

		parent::tearDown();
	}

	#[DataProvider('provideBadOptionsAreRefusedCases')]
	public function testBadOptionsAreRefused(array $args): void
	{
		$this->expectException(InvalidArgumentException::class);

		new DeployInitializer(...$args);
	}

	public static function provideBadOptionsAreRefusedCases(): iterable
	{
		return [
			'target' => [['kubernetes']],
			'ci'     => [[DeployInitializer::TARGET_DOCKER, 'jenkins']],
			'cron'   => [[
				DeployInitializer::TARGET_BARE,
				DeployInitializer::CI_NONE,
				[],
				'www-data',
				'www-data',
				'main',
				'64M',
				true,
				'hourly',
			]],
			'web server' => [[DeployInitializer::TARGET_BARE, 'web_server' => 'lighttpd']],
			'no web server' => [[DeployInitializer::TARGET_BARE, 'web_server' => 'none']],
			'slug'          => [[DeployInitializer::TARGET_BARE, 'slug' => 'My App']],
			'slug dash'     => [[DeployInitializer::TARGET_BARE, 'slug' => '-app']],
			'listen host'   => [[DeployInitializer::TARGET_BARE, 'listen' => 'localhost:5300']],
			'listen port'   => [[DeployInitializer::TARGET_BARE, 'listen' => '70000']],
			'listen zero'   => [[DeployInitializer::TARGET_BARE, 'listen' => '0']],
			'listen ipv4'   => [[DeployInitializer::TARGET_BARE, 'listen' => '999.0.0.1:5300']],
			'listen ipv6'   => [[DeployInitializer::TARGET_BARE, 'listen' => '::1:5300']],
			'basedir path'  => [[DeployInitializer::TARGET_BARE, 'open_basedir' => ['srv/builder']]],
			'basedir colon' => [[DeployInitializer::TARGET_BARE, 'open_basedir' => ['/srv/a:/etc']]],
			'env name'      => [[DeployInitializer::TARGET_BARE, 'pool_env' => ['1ST' => 'x']]],
			'env scope'     => [[DeployInitializer::TARGET_BARE, 'pool_env' => ['OZ_SCOPE_NAME' => 'x']]],
			'env quote'     => [[DeployInitializer::TARGET_BARE, 'pool_env' => ['A' => 'x"y']]],
			'env dollar'    => [[DeployInitializer::TARGET_BARE, 'pool_env' => ['A' => '${HOME}']]],
		];
	}

	public function testDockerPlanIsThePackageSample(): void
	{
		// With no program: what a project declaring some gets besides is the next test's.
		$plan  = new DeployInitializer(DeployInitializer::TARGET_DOCKER, programs: [])->plan();
		$paths = \array_map(static fn($f): string => $f->path, $plan->files());

		self::assertContains('docker' . \DIRECTORY_SEPARATOR . 'Dockerfile', $paths);
		self::assertContains('docker' . \DIRECTORY_SEPARATOR . 'compose.yaml', $paths);

		// Every file comes from conf/docker/, so the generated deployment cannot drift from the
		// documented sample.
		$source = \dirname(OZ_OZONE_DIR) . \DIRECTORY_SEPARATOR . 'conf' . \DIRECTORY_SEPARATOR . 'docker';

		foreach ($plan->files() as $file) {
			$relative = \substr($file->path, \strlen('docker' . \DIRECTORY_SEPARATOR));

			self::assertSame(
				\file_get_contents($source . \DIRECTORY_SEPARATOR . $relative),
				$file->content,
				$file->path
			);
		}
	}

	/**
	 * A project with programs gets Node in its PHP image and a service per long-lived program, in a
	 * file of its own beside the sample, so the sample stays the package's.
	 */
	public function testDockerPlanAddsNodeAndAServicePerLongLivedProgram(): void
	{
		$programs = [
			new Program('renderer', ['node', 'dist/render.js', 'a$b'], ProgramMode::SERVICE, 5, '/srv/app'),
			new Program('checker', ['node', 'dist/check.js'], ProgramMode::SPAWN, 5, '/srv/app'),
		];
		$file = new DeployInitializer(DeployInitializer::TARGET_DOCKER, programs: $programs)
			->plan()
			->get('docker' . \DIRECTORY_SEPARATOR . 'compose.programs.yaml');

		self::assertNotNull($file);
		self::assertStringContainsString('target: app-node', $file->content);
		self::assertStringContainsString('- run:/var/www/html/.ozone/run', $file->content);
		self::assertStringContainsString(
			"  program-renderer:\n    <<: *node\n    restart: unless-stopped\n    entrypoint: []\n"
				. "    command: [\"node\", \"dist/render.js\", \"a$\$b\"]\n"
				. "    environment:\n      OZ_PROGRAM_SOCKET: \"/var/www/html/.ozone/run/renderer.sock\"\n",
			$file->content
		);
		self::assertStringNotContainsString('program-checker', $file->content);

		self::assertNull(
			new DeployInitializer(DeployInitializer::TARGET_DOCKER, programs: [])
				->plan()
				->get('docker' . \DIRECTORY_SEPARATOR . 'compose.programs.yaml')
		);
	}

	public function testTheEntrypointIsGeneratedExecutable(): void
	{
		$plan = new DeployInitializer(DeployInitializer::TARGET_DOCKER)->plan();
		$file = $plan->get('docker' . \DIRECTORY_SEPARATOR . 'docker-entrypoint.sh');

		self::assertNotNull($file);
		self::assertTrue($file->executable, 'a shell script that is not executable is useless');
	}

	public function testBarePlanHasOneVhostAndOnePoolPerScope(): void
	{
		$initializer = new DeployInitializer(DeployInitializer::TARGET_BARE);
		$plan        = $initializer->plan();
		$paths       = \array_map(static fn($f): string => $f->path, $plan->files());
		$scopes      = $initializer->scopes();

		self::assertNotEmpty($scopes);

		$vhosts = \array_filter($paths, static fn(string $p): bool => \str_contains($p, 'nginx'));
		$pools  = \array_filter($paths, static fn(string $p): bool => \str_contains($p, 'php-fpm'));

		self::assertCount(\count($scopes), $vhosts);
		self::assertCount(\count($scopes), $pools);
	}

	public function testEveryNginxFileSendsRobotsTxtToTheEntryPoint(): void
	{
		$checked = 0;

		foreach ([DeployInitializer::TARGET_BARE, DeployInitializer::TARGET_DOCKER] as $target) {
			foreach (new DeployInitializer($target)->plan()->files() as $file) {
				if (!\str_contains($file->path, 'nginx')) {
					continue;
				}

				++$checked;

				// `/robots.txt` is a route: a file of that name left in the document root, or none at
				// all, must not be what a crawler is answered.
				self::assertStringContainsString(
					"location = /robots.txt {\n\t\trewrite ^ /index.php last;\n\t}",
					$file->content,
					$file->path
				);
			}
		}

		// a vhost per scope of the bare target, and the docker sample's server
		self::assertGreaterThanOrEqual(2, $checked);
	}

	public function testBarePlanCarriesTheCronTimerAndTheWorkerTemplateUnit(): void
	{
		$paths = \array_map(
			static fn($f): string => $f->path,
			new DeployInitializer(DeployInitializer::TARGET_BARE)->plan()->files()
		);

		$units = \array_values(\array_filter($paths, static fn(string $p): bool => \str_contains($p, 'systemd')));

		self::assertCount(3, $units, 'a cron service, its timer, and the worker template unit');

		$joined = \implode(' ', $units);

		self::assertStringContainsString('-cron.service', $joined);
		self::assertStringContainsString('-cron.timer', $joined);
		self::assertStringContainsString('-worker@.service', $joined);
	}

	/**
	 * The units run `oz` with the PHP given (`--php`), which must be an executable file; else with
	 * this machine's, which the rest of the plan already takes the server to be.
	 */
	public function testTheUnitsRunOzWithThePhpGivenOrThisMachines(): void
	{
		$root = ExecutableTree::create();

		try {
			$given = ExecutableTree::file($root, 'opt/php/bin/php');

			foreach ([$given => $given, '' => \PHP_BINARY] as $option => $php) {
				$units = self::systemdUnits(new DeployInitializer(DeployInitializer::TARGET_BARE, php: $option));

				self::assertCount(2, $units);

				foreach ($units as $path => $content) {
					self::assertStringContainsString('ExecStart=' . $php . ' ', $content, $path);
				}
			}

			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessageIsOrContains('--php is "' . $root . '/nowhere/php", which is not the absolute path');

			new DeployInitializer(DeployInitializer::TARGET_BARE, php: $root . '/nowhere/php')->plan();
		} finally {
			ExecutableTree::remove($root);
		}
	}

	/**
	 * A unit for each long-lived program and none for a spawned one: what it runs, where it listens,
	 * and a command line systemd reads as written.
	 */
	public function testBarePlanWritesAUnitPerLongLivedProgram(): void
	{
		$dir      = '/srv/app';
		$programs = [
			new Program('renderer', ['node', 'dist/my renderer.js', '--at=100%', 'say "hi"', 'a$b'], ProgramMode::SERVICE, 5, $dir),
			new Program('checker', ['node', 'dist/check.js'], ProgramMode::SPAWN, 5, $dir),
		];
		$units = self::systemdUnits(new DeployInitializer(DeployInitializer::TARGET_BARE, programs: $programs));
		$found = \array_filter($units, static fn(string $path): bool => \str_contains($path, '-program-'), \ARRAY_FILTER_USE_KEY);

		self::assertCount(1, $found);

		$path    = (string) \array_key_first($found);
		$content = (string) \reset($found);
		$socket  = $programs[0]->socketPath();

		self::assertStringEndsWith('-program-renderer.service', $path);
		self::assertStringContainsString(
			'ExecStart=node "dist/my renderer.js" --at=100%% "say \\"hi\\"" a$$b' . "\n",
			$content
		);
		self::assertStringContainsString('Environment=' . Program::SOCKET_ENV . '=' . $socket . "\n", $content);
		self::assertStringContainsString('ExecStartPre=/bin/mkdir -p ' . \dirname($socket) . "\n", $content);
		self::assertStringContainsString('User=www-data', $content);
		self::assertStringContainsString('Restart=always', $content);

		// The project's own declaration, by default: one spawned program, so no unit.
		self::assertSame(
			[],
			\array_filter(
				self::systemdUnits(new DeployInitializer(DeployInitializer::TARGET_BARE)),
				static fn(string $path): bool => \str_contains($path, '-program-'),
				\ARRAY_FILTER_USE_KEY
			)
		);
	}

	public function testBareCronCanBeTheSchedulerProcess(): void
	{
		$units = [];
		$plan  = new DeployInitializer(DeployInitializer::TARGET_BARE, cron: DeployInitializer::CRON_DAEMON)->plan();

		foreach ($plan->files() as $file) {
			if (\str_contains($file->path, '-cron.')) {
				$units[$file->path] = $file->content;
			}
		}

		// One service and no timer: the process runs a tick every minute itself.
		self::assertCount(1, $units);
		self::assertStringEndsWith('-cron.service', (string) \array_key_first($units));
		self::assertStringContainsString(' cron work', (string) \reset($units));
		self::assertStringContainsString('Restart=always', (string) \reset($units));
	}

	public function testBarePlanTurnsPreloadingOnForThePoolUser(): void
	{
		$ini = self::preloadIni(new DeployInitializer(DeployInitializer::TARGET_BARE, user: 'deploy'));

		self::assertNotNull($ini);

		// the script every build rewrites, which preloads the live release
		$script = app()->getProjectDir()->getRoot() . '.ozone' . \DIRECTORY_SEPARATOR . 'preload.php';

		self::assertStringContainsString('opcache.preload = ' . $script . "\n", $ini->content);

		// PHP-FPM starts as root: without a user, PHP refuses to preload
		self::assertStringContainsString('opcache.preload_user = deploy' . "\n", $ini->content);
	}

	public function testPreloadingCanBeLeftOut(): void
	{
		self::assertNull(self::preloadIni(new DeployInitializer(DeployInitializer::TARGET_BARE, preload: false)));

		// the Docker sample turns it on in its entrypoint (OZ_PRELOAD)
		self::assertNull(self::preloadIni(new DeployInitializer(DeployInitializer::TARGET_DOCKER)));
	}

	public function testNoGeneratedFileKeepsAnUnreplacedToken(): void
	{
		$this->takeCustomDomains();

		$plans = [
			new DeployInitializer(DeployInitializer::TARGET_DOCKER, DeployInitializer::CI_GITHUB)->plan(),
		];

		foreach (Provisioner::WEB_SERVERS as $web_server) {
			if ('none' !== $web_server) {
				$plans[] = new DeployInitializer(DeployInitializer::TARGET_BARE, web_server: $web_server)->plan();
			}
		}

		foreach ($plans as $plan) {
			foreach ($plan->files() as $file) {
				self::assertDoesNotMatchRegularExpression(
					'~__[A-Z][A-Z0-9_]*__~',
					$file->content,
					$file->path
				);
			}
		}
	}

	public function testEverySiteAnswersCertbotFromTheAcmeWebrootAndSendsOzDomainToTheEntryPoint(): void
	{
		$this->takeCustomDomains();

		$checked = 0;

		foreach (['nginx', 'apache', 'caddy'] as $web_server) {
			$plan = new DeployInitializer(DeployInitializer::TARGET_BARE, web_server: $web_server)->plan();

			foreach (self::sites($plan, $web_server) as $path => $content) {
				++$checked;

				self::assertStringContainsString(Provisioner::ACME_WEBROOT, $content, $path);
				self::assertStringContainsString('/.well-known/acme-challenge/', $content, $path);
				self::assertStringContainsString('.well-known/oz-domain', $content, $path);
			}
		}

		self::assertGreaterThanOrEqual(6, $checked, 'a site per host and the custom domains site, per web server');
	}

	public function testTheNginxRulesComeBeforeTheDotfileRefusal(): void
	{
		$this->takeCustomDomains();

		$sites = self::sites(new DeployInitializer(DeployInitializer::TARGET_BARE)->plan(), 'nginx');

		foreach ($sites as $path => $content) {
			$deny = (int) \strpos($content, 'location ~ /\. {');

			// `.well-known` starts with a dot: a regex location listed first would refuse it.
			self::assertGreaterThan(0, $deny, $path);
			self::assertLessThan($deny, \strpos($content, 'location ^~ /.well-known/acme-challenge/ {'), $path);
		}
	}

	public function testNoCustomDomainsSiteNorTimerUnlessAScopeTakesThem(): void
	{
		$paths = \implode(' ', \array_map(
			static fn(DeployFile $f): string => $f->path,
			new DeployInitializer(DeployInitializer::TARGET_BARE)->plan()->files()
		));

		self::assertStringNotContainsString('custom-domains', $paths);
		self::assertStringNotContainsString('-domains.', $paths);
	}

	public function testTheNginxCustomDomainsSiteIsTheDefaultServerReadingEachHostsCertificate(): void
	{
		$scope = $this->takeCustomDomains();
		$site  = self::customDomainsSite(new DeployInitializer(DeployInitializer::TARGET_BARE)->plan(), 'nginx');

		self::assertStringContainsString('listen 80 default_server;', $site);
		self::assertStringContainsString('listen 443 ssl default_server;', $site);
		self::assertStringContainsString(
			'ssl_certificate     ' . Provisioner::CERTS_DIR . '/$ssl_server_name/fullchain.pem;',
			$site
		);
		self::assertStringContainsString(
			'ssl_certificate_key ' . Provisioner::CERTS_DIR . '/$ssl_server_name/privkey.pem;',
			$site
		);
		// the scope's own entry point, with its own pool
		self::assertStringContainsString('-' . $scope . '.sock', $site);
	}

	public function testApacheAndCaddyCustomDomainsSitesAnswerEveryHost(): void
	{
		$this->takeCustomDomains();

		$plan = new DeployInitializer(DeployInitializer::TARGET_BARE, web_server: 'apache')->plan();
		$site = self::customDomainsSite($plan, 'apache');

		self::assertStringContainsString('<VirtualHost *:80>', $site);

		// Apache answers an unnamed host with the first site loaded: its name sorts it first.
		foreach ($plan->files() as $file) {
			if (\str_contains($file->path, 'custom-domains')) {
				self::assertStringStartsWith('000-', \basename($file->path));
			}
		}

		$site = self::customDomainsSite(
			new DeployInitializer(DeployInitializer::TARGET_BARE, web_server: 'caddy')->plan(),
			'caddy'
		);

		self::assertMatchesRegularExpression('~^http:// \{$~m', $site);
	}

	public function testTheDomainsTimerRunsCertifyAsRootInTheProject(): void
	{
		$this->takeCustomDomains();

		$service = null;
		$timer   = null;

		foreach (new DeployInitializer(DeployInitializer::TARGET_BARE)->plan()->files() as $file) {
			if (\str_ends_with($file->path, '-domains.service')) {
				$service = $file->content;
			} elseif (\str_ends_with($file->path, '-domains.timer')) {
				$timer = $file->content;
			}
		}

		self::assertNotNull($service);
		self::assertNotNull($timer);
		self::assertStringContainsString("\nUser=root\n", $service);
		self::assertStringContainsString(
			'WorkingDirectory=' . app()->getProjectDir()->getRoot() . "\n",
			$service
		);
		self::assertMatchesRegularExpression('~^ExecStart=\S+ \S+/vendor/bin/oz domains certify$~m', $service);
		self::assertStringContainsString('OnCalendar=' . DeployInitializer::CERTIFY_EVERY . "\n", $timer);
	}

	public function testApacheAndCaddyAreNotGeneratedForAHostServingSeveralScopes(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessageMatches('~only the nginx site~');

		DeployInitializer::assertAloneAtTheRoot('caddy', 'shared.test', [
			['scope' => 'www', 'path' => '', 'document_root' => '/srv/www', 'pool' => 'p-www'],
			['scope' => 'api', 'path' => '/api', 'document_root' => '/srv/api', 'pool' => 'p-api'],
		]);
	}

	/**
	 * The units, pools and sites are named after the slug given, so a rename of the project does
	 * not rename what is installed on its servers.
	 */
	public function testTheNamesFollowTheSlugGiven(): void
	{
		$paths = \array_map(
			static fn (DeployFile $file): string => $file->path,
			new DeployInitializer(DeployInitializer::TARGET_BARE, slug: 'shop-7')->plan()->files()
		);

		$pools = \array_filter($paths, static fn (string $p): bool => \str_contains($p, 'php-fpm'));

		self::assertNotEmpty($pools);

		foreach ($pools as $pool) {
			self::assertStringStartsWith('deploy' . \DIRECTORY_SEPARATOR . 'php-fpm' . \DIRECTORY_SEPARATOR . 'shop-7-', $pool);
		}

		self::assertContains('deploy' . \DIRECTORY_SEPARATOR . 'systemd' . \DIRECTORY_SEPARATOR . 'shop-7-worker@.service', $paths);
		self::assertContains('deploy' . \DIRECTORY_SEPARATOR . 'logrotate' . \DIRECTORY_SEPARATOR . 'shop-7', $paths);
	}

	/**
	 * Generated from inside a release, the files name the project through `current`, and PHP-FPM
	 * confines it to the deploy root: a release named there is refused every file the moment
	 * `current` points at the next one, which served a blank page on every URL.
	 */
	public function testFilesGeneratedInAReleaseNameItThroughCurrent(): void
	{
		$root    = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'oz_layout_' . \bin2hex(\random_bytes(6));
		$project = $root . '/releases/v3/app';

		\mkdir($project . '/public/www', 0o775, true);
		\symlink($root . '/releases/v3', $root . '/current');

		try {
			self::assertSame(
				$root . '/current/app/public/www',
				DeployInitializer::servedPath($project . '/public/www', $project . '/')
			);
			// Reached through `current` already, it is the same path.
			self::assertSame(
				$root . '/current/app/public/www',
				DeployInitializer::servedPath($root . '/current/app/public/www', $root . '/current/app/')
			);
			self::assertSame('/elsewhere/x', DeployInitializer::servedPath('/elsewhere/x', $project));
			self::assertSame($root, DeployInitializer::baseDir($project . '/'));

			// A project of its own is served, and confined, where it is.
			$alone = $root . '/alone';

			\mkdir($alone);

			self::assertSame($alone . '/public', DeployInitializer::servedPath($alone . '/public', $alone));
			self::assertSame($alone, DeployInitializer::baseDir($alone . '/'));
		} finally {
			\exec(\sprintf('rm -rf %s', \escapeshellarg($root)));
		}
	}

	public function testThePoolConfinesTheProjectToItsBaseDirectory(): void
	{
		$plan = new DeployInitializer(DeployInitializer::TARGET_BARE)->plan();
		$base = DeployInitializer::baseDir(app()->getProjectDir()->getRoot());
		$seen = 0;

		foreach ($plan->files() as $file) {
			if (\str_contains($file->path, 'php-fpm')) {
				self::assertStringContainsString(
					"\nphp_admin_value[open_basedir] = {$base}:/tmp:/usr/share/php\n",
					$file->content
				);
				++$seen;
			}
		}

		self::assertGreaterThan(0, $seen);
	}

	/**
	 * Every site compresses text beyond HTML: a distribution's nginx compresses HTML alone, and a
	 * script bundle crossed the wire whole.
	 */
	public function testEverySiteCompressesText(): void
	{
		$this->takeCustomDomains();

		foreach (['nginx', 'apache', 'caddy'] as $web_server) {
			$sites = self::sites(new DeployInitializer(DeployInitializer::TARGET_BARE, web_server: $web_server)->plan(), $web_server);

			self::assertGreaterThanOrEqual(2, \count($sites), $web_server . ': a scope site and the custom domains site');

			foreach ($sites as $path => $content) {
				match ($web_server) {
					'nginx'  => self::assertMatchesRegularExpression(
						'~\n\tgzip on;\n(?:.*\n)*?\tgzip_types [^;]*application/javascript[^;]*application/json[^;]*;~',
						$content,
						$path
					),
					'apache' => self::assertMatchesRegularExpression(
						'~<IfModule mod_deflate\.c>\s*<IfModule mod_filter\.c>\s*AddOutputFilterByType DEFLATE text/html [^\n]*text/css~',
						$content,
						$path
					),
					default  => self::assertStringContainsString("encode zstd gzip {\n", $content, $path),
				};
			}
		}

		$shared = DeployInitializer::sharedVhost('shared.test', 'P', '8M', [
			['scope' => 'www', 'path' => '', 'document_root' => '/srv/www', 'pool' => 'p-www'],
			['scope' => 'api', 'path' => '/api', 'document_root' => '/srv/api', 'pool' => 'p-api'],
		]);

		self::assertStringContainsString("\n\tgzip on;\n", $shared);
		self::assertDoesNotMatchRegularExpression('~gzip_types[^;]*text/html~', $shared, 'nginx warns on text/html listed again');
		self::assertStringContainsString("\n\tbrotli on;\n", $shared);
	}

	/**
	 * nginx's sites compress with brotli besides gzip, unless told the server has no module for it:
	 * an nginx without the module refuses the whole site.
	 */
	public function testNginxCompressesWithBrotliUnlessLeftOut(): void
	{
		foreach (self::sites(new DeployInitializer(DeployInitializer::TARGET_BARE)->plan(), 'nginx') as $path => $content) {
			self::assertMatchesRegularExpression('~\n\tbrotli on;\n(?:.*\n)*?\tbrotli_types [^;]*application/json~', $content, $path);
			self::assertStringContainsString("\n\tgzip on;\n", $content, $path);
		}

		$sites = self::sites(new DeployInitializer(DeployInitializer::TARGET_BARE, brotli: false)->plan(), 'nginx');

		self::assertNotEmpty($sites);

		foreach ($sites as $path => $content) {
			self::assertStringNotContainsString('brotli', $content, $path);
			self::assertStringContainsString("\n\tgzip on;\n", $content, $path);
		}
	}

	/**
	 * Every prefix served as files is served as `static/` is: at a host's root a location following
	 * links, with a cache header and a 404 for a missing file; below a shared host's path an alias.
	 * A plugin adds one; OZone's own is `static` alone.
	 */
	public function testAPluginsPrefixIsServedAsFilesAsStaticIs(): void
	{
		self::assertSame(['static'], DeployInitializer::publicPrefixes());

		$off = PublicPrefixesCollect::listen(static fn (PublicPrefixesCollect $collect) => $collect->add('assets/app'));

		try {
			$root   = self::sites(new DeployInitializer(DeployInitializer::TARGET_BARE)->plan(), 'nginx');
			$shared = DeployInitializer::sharedVhost('h.example.com', 'P', '10M', [
				['scope' => 'web', 'path' => '', 'document_root' => '/srv/web', 'pool' => 'p-web'],
				['scope' => 'api', 'path' => '/api', 'document_root' => '/srv/api', 'pool' => 'p-api'],
			], false);
		} finally {
			$off();
		}

		$cache = 'add_header Cache-Control "' . DeployInitializer::PUBLIC_CACHE_CONTROL . '";';

		self::assertNotEmpty($root);

		foreach ([...\array_values($root), $shared] as $site) {
			foreach (['static', 'assets/app'] as $prefix) {
				self::assertMatchesRegularExpression(
					'~\n\tlocation /' . \preg_quote($prefix, '~') . '/ \{\n(?:\t\t.*\n)*?\t\tdisable_symlinks off;\n\t\t'
						. \preg_quote($cache, '~') . '\n\t\ttry_files \$uri =404;\n\t\}~',
					$site
				);
			}
		}

		foreach (['static', 'assets/app'] as $prefix) {
			self::assertStringContainsString(
				"\tlocation ^~ /api/{$prefix}/ {\n\t\talias /srv/api/{$prefix}/;\n\t\tdisable_symlinks off;\n\t\t{$cache}\n\t}",
				$shared
			);
		}

		// The alias comes before the prefix sending the rest of the path to PHP: nginx takes the
		// longest `^~` prefix, and both are written so the order reads as it serves.
		self::assertLessThan(\strpos($shared, 'location ^~ /api/ {'), \strpos($shared, 'location ^~ /api/assets/app/ {'));
	}

	public function testAPrefixThatIsNoPathIsRefused(): void
	{
		foreach (['/static', 'static/', '../etc', '.git', 'a//b', 'a b', ''] as $bad) {
			try {
				new PublicPrefixesCollect()->add($bad);
				self::fail(\sprintf('"%s" was taken.', $bad));
			} catch (RuntimeException $e) {
				self::assertStringContainsString('is not a prefix served as files', $e->getMessage());
			}
		}
	}

	/**
	 * Apache and Caddy send the same cache header as nginx for every prefix served as files.
	 */
	public function testApacheAndCaddyCacheThePrefixesServedAsFiles(): void
	{
		$off = PublicPrefixesCollect::listen(static fn (PublicPrefixesCollect $collect) => $collect->add('assets/app'));

		try {
			$apache = self::sites(new DeployInitializer(DeployInitializer::TARGET_BARE, web_server: 'apache')->plan(), 'apache');
			$caddy  = self::sites(new DeployInitializer(DeployInitializer::TARGET_BARE, web_server: 'caddy')->plan(), 'caddy');
		} finally {
			$off();
		}

		$cache = 'Cache-Control "' . DeployInitializer::PUBLIC_CACHE_CONTROL . '"';

		self::assertNotEmpty($apache);
		self::assertNotEmpty($caddy);

		foreach ($apache as $path => $site) {
			self::assertStringContainsString(
				"<LocationMatch \"^/(?:static|assets/app)/\">\n\t\tHeader set {$cache}\n\t</LocationMatch>",
				$site,
				$path
			);
		}

		foreach ($caddy as $path => $site) {
			self::assertStringContainsString("@public path /static/* /assets/app/*\n\theader @public {$cache}\n", $site, $path);
		}
	}

	/**
	 * Every site listens where `--listen` says, in place of port 80: nginx on the address given, or
	 * on every address for a port alone; Apache's virtual hosts on it, with one file of its own
	 * holding the `Listen` the sites share; Caddy on the port, bound to the address.
	 */
	public function testTheSitesListenWhereTheyAreTold(): void
	{
		foreach (self::sites(new DeployInitializer(DeployInitializer::TARGET_BARE)->plan(), 'nginx') as $path => $site) {
			self::assertStringContainsString("\n\tlisten 80;\n\tlisten [::]:80;\n", $site, $path);
		}

		$sites = self::sites(new DeployInitializer(DeployInitializer::TARGET_BARE, listen: '127.0.0.1:5300')->plan(), 'nginx');

		self::assertNotEmpty($sites);

		foreach ($sites as $path => $site) {
			self::assertStringContainsString("\n\tlisten 127.0.0.1:5300;\n", $site, $path);
			self::assertStringNotContainsString('listen 80', $site, $path);
			self::assertStringNotContainsString('listen [::]', $site, $path);
		}

		foreach (self::sites(new DeployInitializer(DeployInitializer::TARGET_BARE, listen: '8080')->plan(), 'nginx') as $path => $site) {
			self::assertStringContainsString("\n\tlisten 8080;\n\tlisten [::]:8080;\n", $site, $path);
		}

		self::assertStringContainsString(
			"\n\tlisten [::1]:5300;\n",
			DeployInitializer::sharedVhost('h.example.com', 'P', '10M', [
				['scope' => 'api', 'path' => '/api', 'document_root' => '/srv/api', 'pool' => 'p-api'],
			], false, '[::1]:5300')
		);

		$plan   = new DeployInitializer(DeployInitializer::TARGET_BARE, web_server: 'apache', slug: 'shop', listen: '127.0.0.1:5300')->plan();
		$apache = self::sites($plan, 'apache');

		self::assertNotEmpty($apache);

		foreach ($apache as $path => $site) {
			self::assertStringContainsString("\n<VirtualHost 127.0.0.1:5300>\n", $site, $path);
		}

		$listen = $plan->get('deploy' . \DIRECTORY_SEPARATOR . 'apache-conf' . \DIRECTORY_SEPARATOR . 'shop-listen.conf');

		self::assertNotNull($listen);
		self::assertStringContainsString("\nListen 127.0.0.1:5300\n", $listen->content);
		self::assertNull(
			new DeployInitializer(DeployInitializer::TARGET_BARE, web_server: 'apache', slug: 'shop')->plan()
				->get('deploy' . \DIRECTORY_SEPARATOR . 'apache-conf' . \DIRECTORY_SEPARATOR . 'shop-listen.conf')
		);

		$caddy = self::sites(new DeployInitializer(DeployInitializer::TARGET_BARE, web_server: 'caddy', listen: '127.0.0.1:5300')->plan(), 'caddy');

		self::assertNotEmpty($caddy);

		foreach ($caddy as $path => $site) {
			self::assertMatchesRegularExpression('~^http://[^ ]+:5300 \{\n\tbind 127\.0\.0\.1\n~m', $site, $path);
		}
	}

	public function testTheCustomDomainsSiteCannotListenElsewhere(): void
	{
		$this->takeCustomDomains();

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('--listen cannot move it');

		new DeployInitializer(DeployInitializer::TARGET_BARE, listen: '127.0.0.1:5300')->plan();
	}

	/**
	 * A pool reads the directories `--open-basedir` adds besides the project's, and carries the
	 * variables `--pool-env` gives it.
	 */
	public function testThePoolTakesDirectoriesAndVariablesGiven(): void
	{
		$plan = new DeployInitializer(
			DeployInitializer::TARGET_BARE,
			open_basedir: ['/srv/builder', '/var/lib/ozone/acme'],
			pool_env: ['OZ_BUILDER_ROOT' => '/srv/builder', 'MODE' => 'a b, c'],
		)->plan();
		$base = DeployInitializer::baseDir(app()->getProjectDir()->getRoot());
		$seen = 0;

		foreach ($plan->files() as $file) {
			if (\str_contains($file->path, 'php-fpm')) {
				self::assertStringContainsString(
					"\nphp_admin_value[open_basedir] = {$base}:/tmp:/usr/share/php:/srv/builder:/var/lib/ozone/acme\n",
					$file->content
				);
				self::assertMatchesRegularExpression(
					'~\nenv\[OZ_SCOPE_NAME\] = [^\n]+\nenv\[OZ_BUILDER_ROOT\] = "/srv/builder"\nenv\[MODE\] = "a b, c"\n~',
					$file->content
				);
				++$seen;
			}
		}

		self::assertGreaterThan(0, $seen);
	}

	public function testCiIsOptional(): void
	{
		$workflow = '.github' . \DIRECTORY_SEPARATOR . 'workflows' . \DIRECTORY_SEPARATOR . 'ci.yml';

		self::assertNull(new DeployInitializer()->plan()->get($workflow));
		self::assertNotNull(
			new DeployInitializer(DeployInitializer::TARGET_DOCKER, DeployInitializer::CI_GITHUB)
				->plan()
				->get($workflow)
		);
	}

	/**
	 * A plugin's checks run after the PHP tests, their values kept whole whatever they hold; without
	 * any, the workflow is OZone's alone.
	 */
	public function testAPluginAddsChecksAfterThePhpTests(): void
	{
		$workflow = '.github' . \DIRECTORY_SEPARATOR . 'workflows' . \DIRECTORY_SEPARATOR . 'ci.yml';
		$steps    = static function () use ($workflow): array {
			$parsed = Yaml::parse((string) new DeployInitializer(DeployInitializer::TARGET_DOCKER, DeployInitializer::CI_GITHUB)
				->plan()
				->get($workflow)?->content);

			self::assertIsArray($parsed);

			return $parsed['jobs']['check']['steps'];
		};

		$plain = $steps();

		self::assertSame('vendor/bin/phpunit', $plain[\count($plain) - 1]['run'] ?? null);

		$off = CiCheckStepsCollect::listen(static function (CiCheckStepsCollect $collect): void {
			$collect->add(new CiCheckStep('Front tests', "pnpm install --frozen-lockfile\npnpm test: all # \"quoted\"", 'actions/setup-node@v4', ['node-version' => '22', 'cache' => 'pnpm']))
				->add(new CiCheckStep('Lint', 'pnpm lint'));
		});

		try {
			$extended = $steps();
		} finally {
			$off();
		}

		self::assertSame($plain, \array_slice($extended, 0, \count($plain)));
		self::assertSame([
			['name' => 'Set up: Front tests', 'uses' => 'actions/setup-node@v4', 'with' => ['node-version' => '22', 'cache' => 'pnpm']],
			['name' => 'Front tests', 'run' => "pnpm install --frozen-lockfile\npnpm test: all # \"quoted\""],
			['name' => 'Lint', 'run' => 'pnpm lint'],
		], \array_slice($extended, \count($plain)));
	}

	public function testAnUnreplacedTokenIsAnError(): void
	{
		// The safety net: a token left behind in an nginx or systemd file would be found the hard
		// way, on a server.
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('~unreplaced token~');

		DeployTemplates::render('logrotate.conf', ['project' => 'P']);
	}

	public function testAnUnknownTemplateIsAnError(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('~Unable to locate~');

		DeployTemplates::render('nope.conf', []);
	}

	public function testRenderSubstitutesEveryToken(): void
	{
		$rendered = DeployTemplates::render('logrotate.conf', [
			'project'  => 'Probe',
			'name'     => 'probe',
			'logs_dir' => '/var/www/probe/.ozone/logs',
			'user'     => 'deploy',
			'group'    => 'deploy',
		]);

		self::assertStringContainsString('/var/www/probe/.ozone/logs/*.log {', $rendered);
		self::assertStringContainsString('su deploy deploy', $rendered);
	}

	/**
	 * Turns custom domains on in the first scope generated for, until the test ends.
	 */
	private function takeCustomDomains(): string
	{
		$scope = new DeployInitializer(DeployInitializer::TARGET_BARE)->scopes()[0];

		Settings::set('oz.domains', 'OZ_CUSTOM_DOMAINS_ENABLED', true, app()->getScope($scope));

		$this->taking = $scope;

		return $scope;
	}

	/**
	 * The sites a plan writes for a web server, by path.
	 *
	 * @return array<string, string>
	 */
	private static function sites(DeployPlan $plan, string $web_server): array
	{
		$sites = [];

		foreach ($plan->files() as $file) {
			if (\str_starts_with($file->path, 'deploy' . \DIRECTORY_SEPARATOR . $web_server . \DIRECTORY_SEPARATOR)) {
				$sites[$file->path] = $file->content;
			}
		}

		return $sites;
	}

	private static function customDomainsSite(DeployPlan $plan, string $web_server): string
	{
		foreach (self::sites($plan, $web_server) as $path => $content) {
			if (\str_contains($path, 'custom-domains')) {
				return $content;
			}
		}

		self::fail(\sprintf('No %s site for the custom domains.', $web_server));
	}

	/**
	 * The systemd services of a plan, by path: the units that run `oz` (a timer runs nothing).
	 *
	 * @return array<string, string>
	 */
	private static function systemdUnits(DeployInitializer $initializer): array
	{
		$units = [];

		foreach ($initializer->plan()->files() as $file) {
			if (\str_contains($file->path, 'systemd') && \str_ends_with($file->path, '.service')) {
				$units[$file->path] = $file->content;
			}
		}

		return $units;
	}

	private static function preloadIni(DeployInitializer $initializer): ?DeployFile
	{
		foreach ($initializer->plan()->files() as $file) {
			if (\str_ends_with($file->path, '-preload.ini')) {
				return $file;
			}
		}

		return null;
	}
}
