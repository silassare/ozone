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

namespace OZONE\Tests\Integration\Cli;

use Override;
use OZONE\Core\Testing\OZTestProject;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Verifies `oz deploy init` in a real project: what it generates, that the content is derived from
 * the project rather than hardcoded, and that it never silently replaces a file an operator has
 * edited.
 *
 * @internal
 */
#[CoversNothing]
final class DeployInitTest extends TestCase
{
	private const string SCOPE  = 'myweb';
	private const string ORIGIN = 'web.example.com';

	private static OZTestProject $proj;

	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$proj = OZTestProject::create('deploy-init-test');
		self::$proj->oz('scopes', 'add', '--name=' . self::SCOPE, '--origin=http://' . self::ORIGIN, '--api=false')
			->mustRun();
	}

	#[Override]
	public static function tearDownAfterClass(): void
	{
		self::$proj->destroy();
		parent::tearDownAfterClass();
	}

	public function testDryRunWritesNothing(): void
	{
		$proc = self::$proj->oz('deploy', 'init', '--dry-run');
		$proc->mustRun();

		self::assertStringContainsString('docker/compose.yaml', $proc->getOutput());
		self::assertDirectoryDoesNotExist(self::path('docker'));
	}

	public function testDockerTargetIsTheSampleOfThePackage(): void
	{
		self::$proj->oz('deploy', 'init', '--target=docker')->mustRun();

		foreach (['Dockerfile', 'compose.yaml', 'docker-entrypoint.sh', 'php.ini'] as $name) {
			self::assertFileExists(self::path('docker/' . $name));
		}

		self::assertTrue(\is_executable(self::path('docker/docker-entrypoint.sh')), 'entrypoint must be executable');

		$compose    = (string) \file_get_contents(self::path('docker/compose.yaml'));
		$entrypoint = (string) \file_get_contents(self::path('docker/docker-entrypoint.sh'));

		// One volume for every state directory: public/*/static are symlinks into data/{scope}/static.
		self::assertStringContainsString('data:/var/www/html/data', $compose);
		self::assertStringNotContainsString('public-static', $compose);

		// The links are not in the image, so each container makes them before anything else.
		self::assertStringContainsString('oz project link', $entrypoint);
	}

	public function testBareTargetDerivesTheVhostFromTheScopeOrigin(): void
	{
		self::$proj->oz('deploy', 'init', '--target=bare', '--user=deploy', '--web-user=nginx')->mustRun();

		// The file is named after the scope's own OZ_DEFAULT_ORIGIN, not after the running scope.
		$vhost_path = self::path('deploy/nginx/' . self::ORIGIN . '.conf');

		self::assertFileExists($vhost_path);

		$vhost = (string) \file_get_contents($vhost_path);

		self::assertStringContainsString('server_name ' . self::ORIGIN . ';', $vhost);
		self::assertStringContainsString('root ' . self::path('public/' . self::SCOPE) . ';', $vhost);

		// The public files are behind a symlink that leaves the document root.
		self::assertStringContainsString('disable_symlinks off;', $vhost);

		// No token survived into a file a web server would read.
		self::assertDoesNotMatchRegularExpression('~__[A-Z][A-Z0-9_]*__~', $vhost);
	}

	/**
	 * Scopes on one host share its vhost, each at its path: the one at the root as a scope alone
	 * is served, the one below it handed its own entry point with `SCRIPT_NAME` at its path, which
	 * is how OZone tells the path it is served at from the path a route reads.
	 */
	public function testScopesOnOneHostShareItsVhostEachAtItsPath(): void
	{
		$host  = 'shared.example.com';
		$added = ['shared-site' => '', 'shared-api' => '/api'];

		foreach ($added as $name => $path) {
			self::$proj->oz(
				'scopes',
				'add',
				'--name=' . $name,
				'--origin=http://' . $host,
				'--path=' . $path,
				'--api=true'
			)->mustRun();
		}

		self::assertMatchesRegularExpression(
			"~'OZ_SCOPE_PATH'\\s*=> '/api'~",
			(string) \file_get_contents(self::path('scopes/shared-api/settings/oz.request.php'))
		);

		try {
			$proc = self::$proj->oz('deploy', 'init', '--target=bare', '--force', '--user=deploy', '--web-user=nginx');
			$proc->run();

			self::assertSame(0, $proc->getExitCode(), $proc->getOutput() . $proc->getErrorOutput());

			$vhost = (string) \file_get_contents(self::path('deploy/nginx/' . $host . '.conf'));

			self::assertSame(1, \substr_count($vhost, 'server_name ' . $host . ';'));
			self::assertStringContainsString('root ' . self::path('public/shared-site') . ';', $vhost);
			self::assertStringContainsString("location = /robots.txt {\n\t\trewrite ^ /index.php last;\n\t}", $vhost);
			self::assertStringContainsString('location ^~ /api/ {', $vhost);
			self::assertStringContainsString(
				'fastcgi_param SCRIPT_FILENAME ' . self::path('public/shared-api') . '/index.php;',
				$vhost
			);
			self::assertStringContainsString('fastcgi_param SCRIPT_NAME /api/index.php;', $vhost);
			self::assertStringContainsString('alias ' . self::path('public/shared-api') . '/static/;', $vhost);
			self::assertStringContainsString('fastcgi_pass unix:/run/php/', $vhost);
			self::assertDoesNotMatchRegularExpression('~__[A-Z][A-Z0-9_]*__~', $vhost);

			foreach (\array_keys($added) as $name) {
				self::assertFileExists(self::path('deploy/php-fpm/deploy-init-test-' . $name . '.conf'));
			}
		} finally {
			// As the other tests of this class expect the project.
			foreach (\array_keys($added) as $name) {
				new Process(['rm', '-rf', self::path('scopes/' . $name), self::path('public/' . $name)])->mustRun();
			}
		}
	}

	/**
	 * A scope with logs of its own cannot be served by a process serving another scope, which wired
	 * its logs once; a deploy only reads its server name, which wires nothing, and generates its
	 * vhost like any other's.
	 */
	public function testAScopeWithLogsOfItsOwnStillGetsItsVhost(): void
	{
		$scope = 'own-logs';
		$host  = 'logs.example.com';

		self::$proj->oz('scopes', 'add', '--name=' . $scope, '--origin=http://' . $host, '--api=true')->mustRun();
		self::$proj->writeFile(
			'scopes/' . $scope . '/settings/oz.logs.php',
			"<?php\n\ndeclare(strict_types=1);\n\nreturn ['OZ_LOG_OF_ITS_OWN' => true];\n"
		);

		try {
			$proc = self::$proj->oz('deploy', 'init', '--target=bare', '--force', '--user=deploy', '--web-user=nginx');
			$proc->run();

			self::assertSame(0, $proc->getExitCode(), $proc->getOutput() . $proc->getErrorOutput());
			self::assertStringContainsString(
				'server_name ' . $host . ';',
				(string) \file_get_contents(self::path('deploy/nginx/' . $host . '.conf'))
			);
		} finally {
			// As the other tests of this class expect the project.
			new Process(['rm', '-rf', self::path('scopes/' . $scope), self::path('public/' . $scope)])->mustRun();
		}
	}

	public function testBarePoolCarriesTheScopeAndTheRequestedUser(): void
	{
		$pool = (string) \file_get_contents(self::poolPath(self::SCOPE));

		self::assertStringContainsString('env[OZ_SCOPE_NAME] = ' . self::SCOPE, $pool);
		self::assertStringContainsString('user = deploy', $pool);
		self::assertStringContainsString('listen.owner = nginx', $pool);
		self::assertStringContainsString('open_basedir] = ' . \rtrim(self::path(''), \DIRECTORY_SEPARATOR), $pool);
		self::assertDoesNotMatchRegularExpression('~__[A-Z][A-Z0-9_]*__~', $pool);
	}

	public function testBareGeneratesForEveryScopeIncludingTheRootOne(): void
	{
		self::assertFileExists(self::poolPath('root'));
		self::assertFileExists(self::poolPath(self::SCOPE));
	}

	public function testBareSystemdUnitsAreRealUnitFilesPointingAtTheProject(): void
	{
		// Named as systemd expects, so they are copied rather than transcribed out of a text file.
		$cron   = (string) \file_get_contents(self::path('deploy/systemd/deploy-init-test-cron.service'));
		$timer  = (string) \file_get_contents(self::path('deploy/systemd/deploy-init-test-cron.timer'));
		$worker = (string) \file_get_contents(self::path('deploy/systemd/deploy-init-test-worker@.service'));

		foreach ([$cron, $timer, $worker] as $unit) {
			self::assertDoesNotMatchRegularExpression('~__[A-Z][A-Z0-9_]*__~', $unit);
		}

		foreach ([$cron, $worker] as $unit) {
			self::assertStringContainsString('WorkingDirectory=' . \rtrim(self::path(''), \DIRECTORY_SEPARATOR), $unit);
			self::assertStringContainsString('User=deploy', $unit);
		}

		self::assertStringContainsString('cron run', $cron);
		self::assertStringContainsString('Unit=deploy-init-test-cron.service', $timer);
		self::assertStringContainsString('jobs work', $worker);
		self::assertStringContainsString('%i', $worker, 'the worker unit is a template unit');
	}

	/**
	 * What the project declares in `oz.programs` is read by the command: a unit for its long-lived
	 * program, from its own path, and none for a spawned one.
	 */
	public function testAProjectsLongLivedProgramGetsAUnit(): void
	{
		self::$proj->setSetting('oz.programs', 'OZ_PROGRAMS', [
			'renderer' => ['command' => ['node', 'dist/render.js'], 'mode' => 'service'],
			'checker'  => ['command' => ['node', 'dist/check.js']],
		]);

		try {
			self::$proj->oz('deploy', 'init', '--target=bare', '--force', '--user=deploy', '--web-user=nginx')
				->mustRun();

			$project = \rtrim(self::path(''), \DIRECTORY_SEPARATOR);
			$unit    = (string) \file_get_contents(self::path('deploy/systemd/deploy-init-test-program-renderer.service'));

			self::assertStringContainsString('ExecStart=node dist/render.js' . "\n", $unit);
			self::assertStringContainsString('WorkingDirectory=' . $project, $unit);
			self::assertStringContainsString('Environment=OZ_PROGRAM_SOCKET=' . $project . '/.ozone/run/renderer.sock', $unit);
			self::assertFileDoesNotExist(self::path('deploy/systemd/deploy-init-test-program-checker.service'));
		} finally {
			self::$proj->setSetting('oz.programs', 'OZ_PROGRAMS', []);
		}
	}

	public function testBareTurnsPreloadingOnAsThePoolUser(): void
	{
		$ini = (string) \file_get_contents(self::path('deploy/php/deploy-init-test-preload.ini'));

		self::assertStringContainsString('opcache.preload = ' . self::path('.ozone/preload.php') . "\n", $ini);
		self::assertStringContainsString('opcache.preload_user = deploy' . "\n", $ini);
		self::assertDoesNotMatchRegularExpression('~__[A-Z][A-Z0-9_]*__~', $ini);
	}

	/**
	 * The GitHub workflow is written unless `--ci=none` refuses it.
	 */
	public function testCiWorkflowIsGeneratedUnlessRefused(): void
	{
		@\unlink(self::path('.github/workflows/ci.yml'));

		self::$proj->oz('deploy', 'init', '--target=docker', '--ci=none', '--force')->mustRun();

		self::assertFileDoesNotExist(self::path('.github/workflows/ci.yml'));

		self::$proj->oz('deploy', 'init', '--target=docker', '--branch=release', '--force')->mustRun();

		$workflow = (string) \file_get_contents(self::path('.github/workflows/ci.yml'));

		self::assertStringContainsString('branches: [release]', $workflow);
		self::assertStringContainsString('${{ secrets.DEPLOY_HOST }}', $workflow, 'GitHub expressions must survive');
		self::assertStringContainsString('oz doctor check', $workflow);
		self::assertDoesNotMatchRegularExpression('~__[A-Z][A-Z0-9_]*__~', $workflow);
	}

	public function testAnEditedFileIsKeptUnlessForced(): void
	{
		$path = self::path('docker/php.ini');

		\file_put_contents($path, "; edited by the operator\n");

		$proc = self::$proj->oz('deploy', 'init', '--target=docker');
		$proc->mustRun();

		self::assertSame("; edited by the operator\n", \file_get_contents($path));
		self::assertStringContainsString('already there, kept', $proc->getOutput());

		self::$proj->oz('deploy', 'init', '--target=docker', '--force')->mustRun();

		self::assertNotSame("; edited by the operator\n", \file_get_contents($path));
	}

	public function testAnUnknownTargetIsRefused(): void
	{
		$proc = self::$proj->oz('deploy', 'init', '--target=kubernetes');
		$proc->run();

		self::assertNotSame(0, $proc->getExitCode());
		self::assertStringContainsString(
			'kubernetes',
			(string) \preg_replace('~\s+~', ' ', $proc->getOutput() . $proc->getErrorOutput())
		);
	}

	private static function poolPath(string $scope): string
	{
		return self::path('deploy/php-fpm/deploy-init-test-' . $scope . '.conf');
	}

	private static function path(string $relative): string
	{
		$path = self::$proj->getPath();

		return '' === $relative
			? $path
			: $path . \DIRECTORY_SEPARATOR . \str_replace('/', \DIRECTORY_SEPARATOR, $relative);
	}
}
