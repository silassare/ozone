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

namespace OZONE\Core\Cli\Deploy;

use InvalidArgumentException;
use OZONE\Core\App\Context;
use OZONE\Core\App\InstanceLayout;
use OZONE\Core\App\Settings;
use OZONE\Core\Cli\Process;
use OZONE\Core\Cli\Server\LocalHost;
use OZONE\Core\Cli\Utils\Requirements;
use OZONE\Core\Http\Uri;
use OZONE\Core\OZone;
use OZONE\Core\Programs\Enums\ProgramMode;
use OZONE\Core\Programs\Program;
use OZONE\Core\Queue\Queue;
use OZONE\Core\Scopes\Interfaces\ScopeInterface;
use Throwable;

/**
 * Class DeployInitializer.
 *
 * Builds the {@see DeployPlan} of `oz deploy init`.
 *
 * A pure function of the project and the options: it reads settings and resolves directories, and
 * writes nothing, so the plan can be listed with `--dry-run` and asserted in tests.
 *
 * The two targets are deliberately asymmetric. **docker** copies `conf/docker/` out of the package,
 * so the generated files and the documented samples cannot drift apart. **bare** generates one
 * nginx vhost and one PHP-FPM pool per scope, from that scope's own `OZ_DEFAULT_ORIGIN`, plus the
 * systemd units for the cron runner and the queue workers -- things no sample can get right without
 * knowing the project's paths -- and the PHP-FPM setting that turns OPcache preloading on, which the
 * Docker sample does in its entrypoint.
 */
final readonly class DeployInitializer
{
	public const string TARGET_DOCKER = 'docker';
	public const string TARGET_BARE   = 'bare';

	/**
	 * Where the Docker sample puts the project in its images (its `WORKDIR`).
	 */
	public const string DOCKER_PROJECT_DIR = '/var/www/html';

	public const string CI_GITHUB = 'github';
	public const string CI_NONE   = 'none';

	/**
	 * Cron on a bare server: a systemd timer starting `oz cron run` every minute.
	 */
	public const string CRON_TIMER = 'timer';

	/**
	 * Cron on a bare server: `oz cron work`, a long-running process, as a service.
	 */
	public const string CRON_DAEMON = 'daemon';

	/**
	 * @param string       $target   {@see self::TARGET_DOCKER} or {@see self::TARGET_BARE}
	 * @param string       $ci       {@see self::CI_GITHUB} or {@see self::CI_NONE}
	 * @param list<string> $scopes   the scopes to generate for; every one of the project by default
	 * @param string       $user     the system user PHP runs as
	 * @param string       $web_user the system user the web server runs as
	 * @param string       $branch   the branch CI deploys from
	 * @param string       $max_body the largest request body to accept
	 * @param bool         $preload  for a bare server: whether PHP-FPM preloads the project
	 * @param string       $cron     for a bare server: {@see self::CRON_TIMER} or {@see self::CRON_DAEMON}
	 * @param null|string  $php      for a bare server: the PHP command line its units run `oz` with;
	 *                               by default this machine's ({@see Process::hostPhpBinary()}),
	 *                               which the rest of the plan already takes the server to be: the
	 *                               project's paths and the PHP-FPM pool's version are this one's
	 * @param null|list<Program> $programs the programs to write units for, the long-lived ones;
	 *                                     by default those `oz.programs` declares
	 */
	public function __construct(
		private string $target = self::TARGET_DOCKER,
		private string $ci = self::CI_NONE,
		private array $scopes = [],
		private string $user = 'www-data',
		private string $web_user = 'www-data',
		private string $branch = 'main',
		private string $max_body = '64M',
		private bool $preload = true,
		private string $cron = self::CRON_TIMER,
		private ?string $php = null,
		private ?array $programs = null,
	) {
		if (!\in_array($this->target, [self::TARGET_DOCKER, self::TARGET_BARE], true)) {
			throw new InvalidArgumentException(\sprintf('Unknown deploy target "%s".', $this->target));
		}

		if (!\in_array($this->ci, [self::CI_GITHUB, self::CI_NONE], true)) {
			throw new InvalidArgumentException(\sprintf('Unknown CI provider "%s".', $this->ci));
		}

		if (!\in_array($this->cron, [self::CRON_TIMER, self::CRON_DAEMON], true)) {
			throw new InvalidArgumentException(\sprintf('Unknown cron set-up "%s".', $this->cron));
		}
	}

	/**
	 * The plan for these options.
	 */
	public function plan(): DeployPlan
	{
		$plan = new DeployPlan();

		self::TARGET_DOCKER === $this->target ? $this->planDocker($plan) : $this->planBare($plan);

		if (self::CI_GITHUB === $this->ci) {
			$this->planGithub($plan);
		}

		return $plan;
	}

	/**
	 * The scopes to generate for: those asked for, or every one the project has.
	 *
	 * @return list<string>
	 */
	public function scopes(): array
	{
		if (!empty($this->scopes)) {
			return $this->scopes;
		}

		$names = [ScopeInterface::ROOT_SCOPE];
		$root  = app()->getProjectDir()->resolve('scopes');

		if (\is_dir($root)) {
			foreach (\scandir($root) ?: [] as $entry) {
				if ('.' !== $entry && '..' !== $entry && \is_dir($root . DS . $entry)) {
					$names[] = $entry;
				}
			}
		}

		return $names;
	}

	/**
	 * The Docker sample of the package, copied as `docker/`.
	 */
	private function planDocker(DeployPlan $plan): void
	{
		$source = \dirname(OZ_OZONE_DIR) . DS . 'conf' . DS . 'docker';

		if (!\is_dir($source)) {
			throw new InvalidArgumentException(\sprintf('The Docker sample is missing from the package: %s', $source));
		}

		foreach (self::filesUnder($source) as $relative) {
			// `Dockerfile.dockerignore` is the ignore file of the Dockerfile, and Docker looks for
			// it under that exact name next to the build file.
			$plan->add(new DeployFile(
				'docker' . DS . $relative,
				(string) \file_get_contents($source . DS . $relative),
				\str_ends_with($relative, '.sh'),
				'Docker deployment: ' . $relative
			));
		}

		$programs = $this->programs ?? Program::all();

		if ([] === $programs) {
			return;
		}

		$project_name = (string) Settings::get('oz.config', 'OZ_PROJECT_NAME', 'ozone');
		$run_dir      = InstanceLayout::path(self::DOCKER_PROJECT_DIR, InstanceLayout::RUN);
		$services     = '';
		$yaml         = static fn (string $value): string => \json_encode(
			// `$` is compose's own interpolation, doubled to stay the program's.
			\str_replace('$', '$$', $value),
			\JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR
		);

		foreach ($programs as $program) {
			if (ProgramMode::SERVICE !== $program->mode) {
				continue;
			}

			$in_image = new Program(
				$program->name,
				$program->command,
				$program->mode,
				$program->timeout,
				self::DOCKER_PROJECT_DIR
			);

			$services .= \sprintf(
				"  program-%s:\n    <<: *node\n    restart: unless-stopped\n    entrypoint: []\n"
					. "    command: [%s]\n    environment:\n      %s: %s\n",
				$program->name,
				\implode(', ', \array_map($yaml, $program->command)),
				Program::SOCKET_ENV,
				$yaml($in_image->socketPath()),
			);
		}

		$plan->add(new DeployFile(
			'docker' . DS . 'compose.programs.yaml',
			DeployTemplates::render('docker.compose.programs.yaml', [
				'project'  => $project_name,
				'run_dir'  => $run_dir,
				'services' => $services,
			]),
			false,
			'Docker deployment: Node in the PHP image, and a service per long-lived program'
		));
	}

	/**
	 * nginx, PHP-FPM, systemd and logrotate, for a server without Docker.
	 */
	private function planBare(DeployPlan $plan): void
	{
		$app          = app();
		$project      = $app->getProjectDir()->getRoot();
		$project_name = (string) Settings::get('oz.config', 'OZ_PROJECT_NAME', 'ozone');
		$slug         = self::slug($project_name);
		$logs         = $app->getLogsDir()->getRoot();
		$php_version  = \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION;

		// The scopes by the host they are served on: one vhost per host, each scope at its path.
		$sites = [];

		foreach ($this->scopes() as $scope_name) {
			$sites[self::serverName($scope_name)][] = [
				'scope'         => $scope_name,
				'path'          => self::scopePath($scope_name),
				'document_root' => $app->getScope($scope_name)->getDocumentRootDir()->getRoot(),
				'pool'          => $slug . '-' . $scope_name,
			];
		}

		foreach ($sites as $server_name => $served) {
			[$first] = $served;

			if (1 === \count($served) && '' === $first['path']) {
				$plan->add(new DeployFile(
					self::nginxVhostPath($first['scope']),
					DeployTemplates::render('nginx.vhost.conf', [
						'scope'         => $first['scope'],
						'project'       => $project_name,
						'server_name'   => $server_name,
						'document_root' => $first['document_root'],
						'pool_name'     => $first['pool'],
						'max_body_size' => $this->max_body,
					]),
					false,
					\sprintf('nginx vhost for the "%s" scope', $first['scope'])
				));

				continue;
			}

			$plan->add(new DeployFile(
				self::nginxVhostPath($first['scope']),
				self::sharedVhost($server_name, $project_name, $this->max_body, $served),
				false,
				\sprintf(
					'nginx vhost for the scopes %s, each at its path',
					\implode(', ', \array_map(static fn (array $one): string => '"' . $one['scope'] . '"', $served))
				)
			));
		}

		foreach ($this->scopes() as $scope_name) {
			$pool = $slug . '-' . $scope_name;

			$plan->add(new DeployFile(
				'deploy' . DS . 'php-fpm' . DS . $pool . '.conf',
				DeployTemplates::render('php-fpm.pool.conf', [
					'scope'         => $scope_name,
					'project'       => $project_name,
					'pool_name'     => $pool,
					'php_version'   => $php_version,
					'user'          => $this->user,
					'group'         => $this->user,
					'web_user'      => $this->web_user,
					'web_group'     => $this->web_user,
					'logs_dir'      => $logs,
					'project_dir'   => $project,
					'max_body_size' => $this->max_body,
				]),
				false,
				\sprintf('PHP-FPM pool for the "%s" scope', $scope_name)
			));
		}

		if ($this->preload) {
			$plan->add(new DeployFile(
				'deploy' . DS . 'php' . DS . $slug . '-preload.ini',
				DeployTemplates::render('php.preload.ini', [
					'project'      => $project_name,
					'name'         => $slug,
					'php_version'  => $php_version,
					'preload_file' => InstanceLayout::preloadScriptPath($project),
					'user'         => $this->user,
				]),
				false,
				'OPcache preloading, for every pool of the PHP-FPM server'
			));
		}

		$php = Process::hostPhpBinary(new LocalHost(), $this->php);
		$oz  = $project . 'vendor' . DS . 'bin' . DS . 'oz';

		$cron_tokens = [
			'project'     => $project_name,
			'unit'        => $slug . '-cron',
			'user'        => $this->user,
			'group'       => $this->user,
			'project_dir' => $project,
			'php'         => $php,
			'oz'          => $oz,
		];

		// Real unit files, named as systemd expects them, so they are copied rather than
		// transcribed -- and so `systemd-analyze verify` can be run on them.
		if (self::CRON_DAEMON === $this->cron) {
			$plan->add(new DeployFile(
				'deploy' . DS . 'systemd' . DS . $slug . '-cron.service',
				DeployTemplates::render('systemd.cron-daemon.service', $cron_tokens),
				false,
				'systemd service for `oz cron work`, the scheduler process'
			));
		} else {
			foreach (['service' => 'systemd.cron.service', 'timer' => 'systemd.cron.timer'] as $kind => $template) {
				$plan->add(new DeployFile(
					'deploy' . DS . 'systemd' . DS . $slug . '-cron.' . $kind,
					DeployTemplates::render($template, $cron_tokens),
					false,
					\sprintf('systemd %s for `oz cron run`', $kind)
				));
			}
		}

		$plan->add(new DeployFile(
			'deploy' . DS . 'systemd' . DS . $slug . '-worker@.service',
			DeployTemplates::render('systemd.worker.service', [
				'project'     => $project_name,
				'unit'        => $slug . '-worker',
				'user'        => $this->user,
				'group'       => $this->user,
				'project_dir' => $project,
				'php'         => $php,
				'oz'          => $oz,
				'queue'       => Queue::DEFAULT,
			]),
			false,
			'systemd template unit for the queue workers'
		));

		foreach ($this->programs ?? Program::all() as $program) {
			if (ProgramMode::SERVICE !== $program->mode) {
				continue;
			}

			$socket = $program->socketPath();
			$unit   = $slug . '-program-' . $program->name;

			$plan->add(new DeployFile(
				'deploy' . DS . 'systemd' . DS . $unit . '.service',
				DeployTemplates::render('systemd.program.service', [
					'project'     => $project_name,
					'name'        => $program->name,
					'unit'        => $unit,
					'user'        => $this->user,
					'group'       => $this->user,
					'project_dir' => $project,
					'socket_env'  => Program::SOCKET_ENV,
					'socket'      => self::systemdWord($socket),
					'run_dir'     => self::systemdWord(\dirname($socket)),
					'command'     => \implode(' ', \array_map(self::systemdWord(...), $program->command)),
				]),
				false,
				\sprintf('systemd service for the long-lived program "%s"', $program->name)
			));
		}

		$plan->add(new DeployFile(
			'deploy' . DS . 'logrotate' . DS . $slug,
			DeployTemplates::render('logrotate.conf', [
				'project'  => $project_name,
				'name'     => $slug,
				'logs_dir' => $logs,
				'user'     => $this->user,
				'group'    => $this->user,
			]),
			false,
			'logrotate for .ozone/logs'
		));
	}

	/**
	 * One word of a systemd command line or assignment: `%` and `$` doubled, which systemd would
	 * otherwise expand, and quoted when it holds what would split it.
	 */
	private static function systemdWord(string $word): string
	{
		$word = \strtr($word, ['%' => '%%', '$' => '$$']);

		if (\preg_match('~^[A-Za-z0-9_./:=@+,%$-]+$~', $word)) {
			return $word;
		}

		return '"' . \strtr($word, ['\\' => '\\\\', '"' => '\\"']) . '"';
	}

	/**
	 * A GitHub Actions workflow: check, then deploy on a push to the branch.
	 */
	private function planGithub(DeployPlan $plan): void
	{
		$plan->add(new DeployFile(
			'.github' . DS . 'workflows' . DS . 'ci.yml',
			DeployTemplates::render('github.workflow.yml', [
				'project'        => (string) Settings::get('oz.config', 'OZ_PROJECT_NAME', 'ozone'),
				'branch'         => $this->branch,
				'php_version'    => Requirements::minPhpVersion(),
				'php_extensions' => \implode(', ', Requirements::extensions()),
			]),
			false,
			'GitHub Actions: check, then deploy'
		));
	}

	/**
	 * The host a scope answers on: its `OZ_DEFAULT_ORIGIN`, as the scope's own settings resolve it
	 * (read with the scope's settings in use, {@see OZone::inScope()}, whichever scope this process
	 * serves). A read and nothing else, so a scope this process could not serve -- one with logs or
	 * plugins of its own -- still has its server name.
	 */
	public static function serverName(string $scope_name): string
	{
		$origin = OZone::inScope(
			app()->getScope($scope_name),
			static fn (): string => (string) Settings::get('oz.request', 'OZ_DEFAULT_ORIGIN', ''),
			true
		);

		try {
			$host = '' === $origin ? '' : Uri::createFromString($origin)->getHost();
		} catch (Throwable) {
			$host = '';
		}

		// A name the operator has to edit, rather than a vhost that silently answers on the wrong
		// host.
		return '' === $host ? $scope_name . '.example.com' : $host;
	}

	/**
	 * Where the bare target writes the nginx vhost of a scope, relative to the project directory.
	 */
	public static function nginxVhostPath(string $scope_name): string
	{
		return 'deploy' . DS . 'nginx' . DS . self::serverName($scope_name) . '.conf';
	}

	/**
	 * The path a scope is served at on its host (`oz.request.OZ_SCOPE_PATH`, {@see Context::scopePath()}):
	 * empty for its root, `/api` for a scope a web server mounts at `https://example.com/api/`.
	 */
	public static function scopePath(string $scope_name): string
	{
		return OZone::inScope(app()->getScope($scope_name), static fn (): string => Context::scopePath(), true);
	}

	/**
	 * The nginx vhost of a host serving several scopes, or one below its root, each at its path.
	 *
	 * @param list<array{scope: string, path: string, document_root: string, pool: string}> $served
	 */
	public static function sharedVhost(string $server_name, string $project, string $max_body, array $served): string
	{
		return DeployTemplates::render('nginx.vhost.shared.conf', [
			'project'       => $project,
			'server_name'   => $server_name,
			'max_body_size' => $max_body,
			'locations'     => self::sharedLocations($served),
		]);
	}

	/**
	 * The locations of a host serving several scopes, or one below its root: each scope below the
	 * root as a prefix that hands every request to its own entry point, `SCRIPT_NAME` set to its
	 * path, and the scope at the root, if one is, as a scope alone on its host is served.
	 *
	 * @param list<array{scope: string, path: string, document_root: string, pool: string}> $served
	 */
	private static function sharedLocations(array $served): string
	{
		\usort($served, static fn (array $a, array $b): int => \strcmp($b['path'], $a['path']));

		$text = '';

		foreach ($served as $one) {
			$root = \rtrim($one['document_root'], '/');
			$sock = 'unix:/run/php/' . $one['pool'] . '.sock';

			if ('' === $one['path']) {
				$text .= <<<NGINX
						# The "{$one['scope']}" scope, at the root.
						root {$root};
						index index.php;

						# /robots.txt is OZone's route, even where a file of that name was left in the document root.
						location = /robots.txt {
							rewrite ^ /index.php last;
						}

						location /static/ {
							disable_symlinks off;
							add_header Cache-Control "public, max-age=2592000";
							try_files \$uri =404;
						}

						location / {
							try_files \$uri \$uri/ /index.php?\$query_string;
						}

						location ~ \\.php\$ {
							include fastcgi_params;
							fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
							fastcgi_param DOCUMENT_ROOT \$realpath_root;
							fastcgi_pass {$sock};
							fastcgi_index index.php;
							fastcgi_hide_header X-Powered-By;
						}


					NGINX;

				continue;
			}

			$path = $one['path'];

			$text .= <<<NGINX
					# The "{$one['scope']}" scope, at {$path}/.
					location = {$path} {
						return 301 {$path}/;
					}

					location ^~ {$path}/static/ {
						alias {$root}/static/;
						disable_symlinks off;
						add_header Cache-Control "public, max-age=2592000";
					}

					location ^~ {$path}/ {
						location ~ /\\. {
							deny all;
						}

						include fastcgi_params;
						fastcgi_param SCRIPT_FILENAME {$root}/index.php;
						fastcgi_param SCRIPT_NAME {$path}/index.php;
						fastcgi_param DOCUMENT_ROOT {$root};
						fastcgi_pass {$sock};
						fastcgi_hide_header X-Powered-By;
					}


				NGINX;
		}

		return $text;
	}

	/**
	 * The relative paths of every file under a directory.
	 *
	 * @return list<string>
	 */
	private static function filesUnder(string $dir, string $prefix = ''): array
	{
		$found = [];

		foreach (\scandir($dir) ?: [] as $entry) {
			if ('.' === $entry || '..' === $entry) {
				continue;
			}

			$path     = $dir . DS . $entry;
			$relative = '' === $prefix ? $entry : $prefix . DS . $entry;

			$found = \is_dir($path)
				? \array_merge($found, self::filesUnder($path, $relative))
				: \array_merge($found, [$relative]);
		}

		\sort($found);

		return $found;
	}

	/**
	 * A name usable in a unit, pool or file name.
	 */
	private static function slug(string $value): string
	{
		$slug = \strtolower((string) \preg_replace('~[^A-Za-z0-9]+~', '-', $value));

		return \trim($slug, '-') ?: 'ozone';
	}
}
