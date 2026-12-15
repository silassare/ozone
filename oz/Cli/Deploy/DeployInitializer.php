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
use OZONE\Core\Domains\CustomDomains;
use OZONE\Core\Cli\Deploy\Events\CiCheckStepsCollect;
use OZONE\Core\Cli\Deploy\Events\PublicPrefixesCollect;
use OZONE\Core\Cli\Process;
use OZONE\Core\Cli\Server\Enums\PackageManager;
use OZONE\Core\Cli\Server\LocalHost;
use OZONE\Core\Cli\Server\Provisioner;
use OZONE\Core\Cli\Utils\Requirements;
use OZONE\Core\Http\Uri;
use OZONE\Core\OZone;
use OZONE\Core\Programs\Enums\ProgramMode;
use OZONE\Core\Programs\Program;
use OZONE\Core\Queue\Queue;
use OZONE\Core\Scopes\Interfaces\ScopeInterface;
use OZONE\Core\Scopes\StateLayout;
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
	 * The media types a generated site compresses, besides `text/html`, which every web server
	 * compresses once compression is on (nginx warns when it is listed again).
	 *
	 * Text of every kind. Not the images, nor fonts as woff2: they are compressed already, and
	 * compressing them again costs time to make them a little larger.
	 */
	public const array COMPRESSED_TYPES = [
		'text/plain',
		'text/css',
		'text/xml',
		'text/javascript',
		'application/javascript',
		'application/json',
		'application/manifest+json',
		'application/xml',
		'application/rss+xml',
		'image/svg+xml',
	];

	/** Below this size, in bytes, a response is smaller left as it is. */
	public const int COMPRESSED_MIN_BYTES = 1024;

	/** How long a browser keeps a file of a public prefix ({@see self::publicPrefixes()}): 30 days. */
	public const string PUBLIC_CACHE_CONTROL = 'public, max-age=2592000';

	/**
	 * What a site listens on (`--listen`): a port, an IPv4 address and a port, or a bracketed IPv6
	 * address and a port. A host name is not one: a web server binds an address.
	 */
	public const string LISTEN_PATTERN = '~^(?:(?<v4>\d{1,3}(?:\.\d{1,3}){3})|\[(?<v6>[0-9A-Fa-f:.]+)\]):(?<port>\d{1,5})$'
		. '|^(?<only>\d{1,5})$~';

	/** The name of a variable of a pool's environment (`--pool-env`). */
	public const string POOL_ENV_NAME_PATTERN = '~^[A-Za-z_][A-Za-z0-9_]*$~';

	/** The variable of a pool's environment the generated pool sets itself: the scope it serves. */
	public const string POOL_SCOPE_ENV = 'OZ_SCOPE_NAME';

	/** How often the certificates of the custom domains are put in place (`oz domains certify`). */
	public const string CERTIFY_EVERY = '*:0/5';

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
	 * @param string       $web_server for a bare server: the web server to write the sites for, one of
	 *                                  {@see Provisioner::WEB_SERVERS} but `none`
	 * @param null|string  $slug       for a bare server: the name its units, pools, sites and files are
	 *                                  named after, a slug ({@see StateLayout::SLUG_PATTERN}); by default
	 *                                  made from the project's name, which a rename then changes
	 * @param bool         $brotli     for a bare server's nginx: whether its sites compress with brotli
	 *                                  too, which needs the module `oz server provision` installs
	 * @param null|string  $listen     for a bare server: what its sites listen on in place of port 80
	 *                                  ({@see self::LISTEN_PATTERN}), `127.0.0.1:5300` for a site behind
	 *                                  a proxy of the same machine; a port alone listens on every address
	 * @param list<string> $open_basedir for a bare server: directories a pool may read besides the
	 *                                    project's, absolute paths added to its `open_basedir`
	 * @param array<string, string> $pool_env for a bare server: variables added to each pool's
	 *                                        environment, by name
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
		private string $web_server = 'nginx',
		private ?string $slug = null,
		private bool $brotli = true,
		private ?string $listen = null,
		private array $open_basedir = [],
		private array $pool_env = [],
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

		if ('none' === $this->web_server || !\in_array($this->web_server, Provisioner::WEB_SERVERS, true)) {
			throw new InvalidArgumentException(\sprintf('Unknown web server "%s".', $this->web_server));
		}

		if (null !== $this->slug && !\preg_match(StateLayout::SLUG_PATTERN, $this->slug)) {
			throw new InvalidArgumentException(\sprintf(
				'"%s" is not a slug: lowercase letters, digits and dashes, starting and ending with a letter'
					. ' or a digit.',
				$this->slug
			));
		}

		if (null !== $this->listen) {
			self::listenParts($this->listen);
		}

		foreach ($this->open_basedir as $dir) {
			// `:` separates the directories of open_basedir, and a quote or a control character would
			// end the pool's line.
			if (!\str_starts_with($dir, '/') || \preg_match('~[:"\\\\\x00-\x1F\x7F]~', $dir)) {
				throw new InvalidArgumentException(\sprintf(
					'"%s" is not a directory open_basedir can take: an absolute path without ":", a quote,'
						. ' a backslash or a control character.',
					$dir
				));
			}
		}

		foreach ($this->pool_env as $name => $value) {
			if (!\preg_match(self::POOL_ENV_NAME_PATTERN, $name)) {
				throw new InvalidArgumentException(\sprintf(
					'"%s" is not a name of an environment variable: letters, digits and "_", not starting'
						. ' with a digit.',
					$name
				));
			}

			if (self::POOL_SCOPE_ENV === $name) {
				throw new InvalidArgumentException(\sprintf(
					'%s is set by the pool itself, to the scope it serves.',
					self::POOL_SCOPE_ENV
				));
			}

			// The value is written between double quotes, where PHP-FPM's ini reader expands `${...}`.
			if (\preg_match('~["\\\\$\x00-\x1F\x7F]~', $value)) {
				throw new InvalidArgumentException(\sprintf(
					'The value of %s cannot hold a double quote, a backslash, "$" or a control character.',
					$name
				));
			}
		}
	}

	/**
	 * The parts of what a site listens on: its address, null for every address, and its port.
	 *
	 * @return array{0: null|string, 1: int} the address as a web server writes it, an IPv6 one in
	 *                                       brackets
	 *
	 * @throws InvalidArgumentException when it is not one ({@see self::LISTEN_PATTERN})
	 */
	public static function listenParts(string $listen): array
	{
		$error = new InvalidArgumentException(\sprintf(
			'"%s" is not what a site listens on: a port, an IPv4 address and a port (127.0.0.1:5300) or'
				. ' a bracketed IPv6 address and a port ([::1]:5300).',
			$listen
		));

		if (!\preg_match(self::LISTEN_PATTERN, $listen, $m)) {
			throw $error;
		}

		$port = (int) (($m['only'] ?? '') ?: $m['port']);

		if ($port < 1 || $port > 65535) {
			throw $error;
		}

		if ('' !== ($m['v4'] ?? '')) {
			if (false === \filter_var($m['v4'], \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4)) {
				throw $error;
			}

			return [$m['v4'], $port];
		}

		if ('' !== ($m['v6'] ?? '')) {
			if (false === \filter_var($m['v6'], \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
				throw $error;
			}

			return ['[' . $m['v6'] . ']', $port];
		}

		return [null, $port];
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
	 * How the generated files name a path of the project: through the deploy root's `current` link
	 * when the project is in a release ({@see ReleaseLayout::locate()}), so they still name the live
	 * release once `current` has moved; as it is otherwise.
	 *
	 * A file generated from inside a release and naming that release keeps serving it after every
	 * later deploy, or serves nothing once it is pruned.
	 *
	 * @param string $path    a path of the project
	 * @param string $project the project directory
	 */
	public static function servedPath(string $path, string $project): string
	{
		$at = self::releaseOf($project);

		if (null === $at) {
			return $path;
		}

		$release = ReleaseLayout::releaseDir($at['root'], $at['release']);
		$current = ReleaseLayout::currentLink($at['root']);

		foreach ([$path, \realpath($path)] as $one) {
			if (\is_string($one) && ($one === $release || \str_starts_with($one, $release . DS))) {
				return $current . \substr($one, \strlen($release));
			}
		}

		return $path;
	}

	/**
	 * What PHP-FPM confines the project's requests to (`open_basedir`): the deploy root when the
	 * project is in a release, the project directory otherwise.
	 *
	 * Never the release, nor `current`: PHP checks the real path of what is opened, so a release
	 * named here is refused every file once `current` points at the next one, and `current` itself
	 * matches no real path at all. The deploy root holds the releases and the shared state they link
	 * to, and nothing else.
	 *
	 * @param string $project the project directory
	 */
	public static function baseDir(string $project): string
	{
		$at = self::releaseOf($project);

		return null === $at ? \rtrim($project, DS) : $at['root'];
	}

	/**
	 * The deploy root and the release a project directory sits in, or null.
	 *
	 * @return null|array{root: string, release: string, project: string}
	 */
	private static function releaseOf(string $project): ?array
	{
		$real = \realpath($project);

		return false === $real ? null : ReleaseLayout::locate($real);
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
		$here         = $app->getProjectDir()->getRoot();
		$project      = self::servedPath($here, $here);
		$project_name = (string) Settings::get('oz.config', 'OZ_PROJECT_NAME', 'ozone');
		$slug         = $this->slug ?? self::slug($project_name);
		$logs         = self::servedPath($app->getLogsDir()->getRoot(), $here);
		$php_version  = \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION;
		$root_of      = static fn (string $scope_name): string => self::servedPath(
			$app->getScope($scope_name)->getDocumentRootDir()->getRoot(),
			$here
		);

		// The scopes by the host they are served on: one vhost per host, each scope at its path.
		$sites = [];

		foreach ($this->scopes() as $scope_name) {
			$sites[self::serverName($scope_name)][] = [
				'scope'         => $scope_name,
				'path'          => self::scopePath($scope_name),
				'document_root' => $root_of($scope_name),
				'pool'          => $slug . '-' . $scope_name,
			];
		}

		foreach ($sites as $server_name => $served) {
			$this->planSite($plan, $server_name, $project_name, $served);
		}

		$custom = $this->customDomainsScope();

		// The custom domains site is the machine's default server, on 80 and 443: a domain's
		// certificate is asked for over port 80, which a site on another port never answers.
		if (null !== $custom && null !== $this->listen) {
			throw new InvalidArgumentException(\sprintf(
				'The "%s" scope takes custom domains, whose site answers on ports 80 and 443: --listen'
					. ' cannot move it.',
				$custom
			));
		}

		if ('apache' === $this->web_server && null !== $this->listen) {
			[$address, $port] = self::listenParts($this->listen);

			$plan->add(new DeployFile(
				'deploy' . DS . 'apache-conf' . DS . $slug . '-listen.conf',
				DeployTemplates::render('apache.listen.conf', [
					'project' => $project_name,
					'name'    => $slug,
					'listen'  => (null === $address ? '' : $address . ':') . $port,
				]),
				false,
				'Apache\'s Listen directive for the sites, once for all of them'
			));
		}

		if (null !== $custom) {
			$this->planCustomDomains($plan, $project_name, $slug, [
				'scope'         => $custom,
				'path'          => self::scopePath($custom),
				'document_root' => $root_of($custom),
				'pool'          => $slug . '-' . $custom,
			]);
		}

		$base_dir = self::baseDir($here);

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
					'open_basedir'  => \implode(':', [$base_dir, '/tmp', '/usr/share/php', ...$this->open_basedir]),
					'pool_env'      => $this->poolEnv(),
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

		// Root's, since certificates are root's: a timer putting the custom domains' certificates in
		// place, as `oz domains certify` refuses to run as anyone else.
		if (null !== $custom) {
			$certify_tokens = [
				'project'     => $project_name,
				'unit'        => $slug . '-domains',
				'project_dir' => $project,
				'php'         => $php,
				'oz'          => $oz,
				'every'       => self::CERTIFY_EVERY,
			];

			$templates = ['service' => 'systemd.domains.service', 'timer' => 'systemd.domains.timer'];

			foreach ($templates as $kind => $template) {
				$plan->add(new DeployFile(
					'deploy' . DS . 'systemd' . DS . $slug . '-domains.' . $kind,
					DeployTemplates::render($template, $certify_tokens),
					false,
					\sprintf('systemd %s for `oz domains certify`, as root', $kind)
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
	 * Whether a host serves one scope, at its root: what an Apache or a Caddy site is generated for.
	 * Several scopes on a host, or one below its root, are served each at its path, which only the
	 * nginx site does yet.
	 *
	 * @param string                                                                          $web_server
	 * @param string                                                                          $server_name
	 * @param list<array{scope: string, path: string, document_root: string, pool: string}> $served
	 *
	 * @throws InvalidArgumentException when the web server is not nginx and the host is not alone at its root
	 */
	public static function assertAloneAtTheRoot(string $web_server, string $server_name, array $served): bool
	{
		$alone = 1 === \count($served) && '' === $served[0]['path'];

		if ('nginx' !== $web_server && !$alone) {
			throw new InvalidArgumentException(\sprintf(
				'%s serves %s, each at its path: only the nginx site is generated for that yet (--web-server=nginx).',
				$server_name,
				\implode(', ', \array_map(
					static fn (array $one): string => \sprintf('"%s" at "%s/"', $one['scope'], $one['path']),
					$served
				))
			));
		}

		return $alone;
	}

	/**
	 * The site of one host, for the web server chosen: one scope at its root, or several scopes (or
	 * one below its root) each at its path, which only the nginx site knows how to serve.
	 *
	 * @param list<array{scope: string, path: string, document_root: string, pool: string}> $served
	 */
	private function planSite(DeployPlan $plan, string $server_name, string $project_name, array $served): void
	{
		[$first] = $served;
		$alone   = self::assertAloneAtTheRoot($this->web_server, $server_name, $served);
		$reason = \sprintf('%s site for the "%s" scope', $this->web_server, $first['scope']);

		if (!$alone) {
			$plan->add(new DeployFile(
				self::sitePath($this->web_server, $server_name),
				self::sharedVhost($server_name, $project_name, $this->max_body, $served, $this->brotli, $this->listen),
				false,
				\sprintf(
					'nginx vhost for the scopes %s, each at its path',
					\implode(', ', \array_map(static fn (array $one): string => '"' . $one['scope'] . '"', $served))
				)
			));

			return;
		}

		[$address, $port] = null === $this->listen ? [null, 80] : self::listenParts($this->listen);

		$tokens = [
			'scope'         => $first['scope'],
			'project'       => $project_name,
			'server_name'   => $server_name,
			'document_root' => $first['document_root'],
			'pool_name'     => $first['pool'],
			'max_body_size' => $this->max_body,
			'acme_webroot'  => Provisioner::ACME_WEBROOT,
			'certs_dir'     => Provisioner::CERTS_DIR,
		];

		$plan->add(new DeployFile(
			self::sitePath($this->web_server, $server_name),
			match ($this->web_server) {
				'apache' => DeployTemplates::render('apache.vhost.conf', [
					...$tokens,
					'vhost_address'  => (null === $address ? '*' : $address) . ':' . $port,
					'max_body_bytes' => (string) self::bytesOf($this->max_body),
					'apache_common'  => self::apacheCommon($first['pool']),
				]),
				'caddy'  => DeployTemplates::render('caddy.vhost.conf', [
					...$tokens,
					'caddy_address' => 'http://' . $server_name . (null === $this->listen ? '' : ':' . $port),
					'caddy_common'  => self::caddyCommon(
						$first['document_root'],
						$first['pool'],
						$this->max_body,
						null === $address ? null : \trim($address, '[]')
					),
				]),
				default  => DeployTemplates::render('nginx.vhost.conf', [
					...$tokens,
					'listen'           => self::nginxListen($this->listen),
					'compression'      => self::nginxCompression($this->brotli),
					'public_locations' => self::nginxPublicLocations(),
				]),
			},
			false,
			'nginx' === $this->web_server ? \sprintf('nginx vhost for the "%s" scope', $first['scope']) : $reason
		));
	}

	/**
	 * The site answering the hosts no other names, for the scope taking custom domains.
	 *
	 * @param array{scope: string, path: string, document_root: string, pool: string} $one
	 */
	private function planCustomDomains(DeployPlan $plan, string $project_name, string $slug, array $one): void
	{
		$tokens = [
			'scope'         => $one['scope'],
			'project'       => $project_name,
			'name'          => $slug,
			'document_root' => $one['document_root'],
			'max_body_size' => $this->max_body,
			'acme_webroot'  => Provisioner::ACME_WEBROOT,
			'certs_dir'     => Provisioner::CERTS_DIR,
		];

		self::assertAloneAtTheRoot($this->web_server, 'The custom domains site', [$one]);

		// Apache answers a host no site names with the first site loaded: the name sorts it first.
		$name = ('apache' === $this->web_server ? '000-' : '') . $slug . '-custom-domains';

		$plan->add(new DeployFile(
			self::sitePath($this->web_server, $name),
			match ($this->web_server) {
				'apache' => DeployTemplates::render('apache.custom-domains.conf', [
					...$tokens,
					'max_body_bytes' => (string) self::bytesOf($this->max_body),
					'apache_common'  => self::apacheCommon($one['pool']),
				]),
				'caddy'  => DeployTemplates::render('caddy.custom-domains.conf', [
					...$tokens,
					'caddy_common' => self::caddyCommon($one['document_root'], $one['pool'], $this->max_body),
				]),
				default  => DeployTemplates::render('nginx.custom-domains.conf', [
					...$tokens,
					'locations'   => self::sharedLocations([$one]),
					'compression' => self::nginxCompression($this->brotli),
				]),
			},
			false,
			\sprintf('%s site answering the custom domains of the "%s" scope', $this->web_server, $one['scope'])
		));
	}

	/**
	 * The scope taking custom domains (`OZ_CUSTOM_DOMAINS_ENABLED`, read with the scope's own
	 * settings as {@see self::serverName()} reads its origin); null when none does.
	 *
	 * @throws InvalidArgumentException when several do: the hosts nobody names go to one site
	 */
	private function customDomainsScope(): ?string
	{
		$taking = [];

		foreach ($this->scopes() as $scope_name) {
			if (OZone::inScope(app()->getScope($scope_name), static fn (): bool => CustomDomains::isEnabled(), true)) {
				$taking[] = $scope_name;
			}
		}

		if (\count($taking) > 1) {
			throw new InvalidArgumentException(\sprintf(
				'The scopes %s all take custom domains, and the hosts no site names go to one of them: turn'
					. ' OZ_CUSTOM_DOMAINS_ENABLED on in one scope only.',
				\implode(', ', \array_map(static fn (string $one): string => '"' . $one . '"', $taking))
			));
		}

		return $taking[0] ?? null;
	}

	/**
	 * Where the bare target writes a site of a web server, relative to the project directory.
	 */
	private static function sitePath(string $web_server, string $name): string
	{
		return 'deploy' . DS . $web_server . DS . $name . ('caddy' === $web_server ? '.caddy' : '.conf');
	}

	/**
	 * The lines a pool adds to its environment, one per variable of `--pool-env`.
	 */
	private function poolEnv(): string
	{
		$lines = '';

		foreach ($this->pool_env as $name => $value) {
			$lines .= \sprintf("env[%s] = \"%s\"\n", $name, $value);
		}

		return $lines;
	}

	/**
	 * What an Apache site of a scope at its root holds beside its document root: certbot's answers,
	 * PHP through the scope's pool, OZone's own paths, no dotfile, and every other path that is no
	 * file to the entry point.
	 */
	private static function apacheCommon(string $pool): string
	{
		$acme   = Provisioner::ACME_WEBROOT;
		$sock   = self::fpmSocket($pool);
		$types  = \implode(' ', ['text/html', ...self::COMPRESSED_TYPES]);
		$cache  = self::PUBLIC_CACHE_CONTROL;
		$public = \implode('|', \array_map(\preg_quote(...), self::publicPrefixes()));

		return <<<APACHE
				# The paths served as files, kept by browsers as nginx's sites have them kept (mod_headers).
				<LocationMatch "^/(?:{$public})/">
					Header set Cache-Control "{$cache}"
				</LocationMatch>

				# Text compressed, where mod_deflate and mod_filter are loaded (Debian's Apache loads both).
				<IfModule mod_deflate.c>
					<IfModule mod_filter.c>
						AddOutputFilterByType DEFLATE {$types}
					</IfModule>
				</IfModule>

				# The answers to certbot's HTTP challenges, whatever web server reads them.
				Alias /.well-known/acme-challenge/ {$acme}/.well-known/acme-challenge/
				<Directory {$acme}>
					Require all granted
				</Directory>

				<FilesMatch "\\.php$">
					SetHandler "proxy:unix:{$sock}|fcgi://localhost"
				</FilesMatch>

				RewriteEngine On
				RewriteRule ^/\\.well-known/acme-challenge/ - [L]
				# OZone's routes, even where a file of that name was left in the document root.
				RewriteRule ^/(robots\\.txt|\\.well-known/oz-domain)$ /index.php [PT,L]
				# Nothing but the entry point is served, and a dotfile has no business being reachable.
				RewriteRule (^|/)\\. - [F]
				RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} !-f
				RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} !-d
				RewriteRule ^ /index.php [PT,L]
			APACHE;
	}

	/**
	 * What a Caddy site of a scope at its root holds: the same as {@see self::apacheCommon()}.
	 *
	 * @param null|string $bind the address it is bound to, without brackets; every one when null
	 */
	private static function caddyCommon(
		string $document_root,
		string $pool,
		string $max_body,
		?string $bind = null
	): string {
		$acme  = Provisioner::ACME_WEBROOT;
		$sock  = self::fpmSocket($pool);
		$bytes  = self::bytesOf($max_body);
		$min    = self::COMPRESSED_MIN_BYTES;
		$cache  = self::PUBLIC_CACHE_CONTROL;
		$public = \implode(' ', \array_map(
			static fn (string $prefix): string => '/' . $prefix . '/*',
			self::publicPrefixes()
		));

		$bind = null === $bind ? '' : "bind {$bind}\n\n";

		return <<<CADDY
				{$bind}root * {$document_root}

				request_body {
					max_size {$bytes}
				}

				# The paths served as files, kept by browsers as nginx's sites have them kept.
				@public path {$public}
				header @public Cache-Control "{$cache}"

				# Text compressed: Caddy's own list of the types worth it.
				encode zstd gzip {
					minimum_length {$min}
				}

				# The answers to certbot's HTTP challenges, whatever web server reads them.
				handle /.well-known/acme-challenge/* {
					root * {$acme}
					file_server
				}

				handle {
					# OZone's routes, even where a file of that name was left in the document root.
					rewrite /robots.txt /index.php
					rewrite /.well-known/oz-domain /index.php

					# Nothing but the entry point is served, and a dotfile has no business being reachable.
					@hidden path_regexp hidden (^|/)\\.
					respond @hidden 403

					php_fastcgi unix/{$sock}
					file_server
				}
			CADDY;
	}

	/**
	 * What an nginx site of the project compresses, at its server level.
	 *
	 * In the site and not in `nginx.conf`, which is the distribution's: Debian's turns gzip on with
	 * every `gzip_types` line commented out, so only `text/html` is compressed, and a script bundle
	 * crosses the wire whole.
	 *
	 * Brotli besides gzip, for the clients that ask for it, when `$brotli`: its directives need the
	 * module (`ngx_brotli`), which `oz server provision` installs with nginx where the distribution
	 * packages it ({@see PackageManager::nginxBrotliPackages()}). An nginx without it refuses the site
	 * as a whole, so a server prepared otherwise is generated for with `--no-brotli`.
	 */
	public static function nginxCompression(bool $brotli = true): string
	{
		$types = \implode(' ', self::COMPRESSED_TYPES);
		$min   = self::COMPRESSED_MIN_BYTES;
		$gzip  = <<<NGINX
				# Text compressed, every kind of it: a distribution's nginx.conf compresses text/html alone.
				gzip on;
				gzip_vary on;
				gzip_proxied any;
				gzip_comp_level 6;
				gzip_min_length {$min};
				gzip_types {$types};
			NGINX;

		if (!$brotli) {
			return $gzip;
		}

		return $gzip . "\n" . <<<NGINX
				brotli on;
				brotli_comp_level 5;
				brotli_min_length {$min};
				brotli_types {$types};
			NGINX;
	}

	/**
	 * The socket a scope's PHP-FPM pool listens on, as `php-fpm.pool.conf` declares it.
	 */
	private static function fpmSocket(string $pool): string
	{
		return '/run/php/' . $pool . '.sock';
	}

	/**
	 * A size as PHP and nginx write it (`64M`, `512K`, `1G`, or bytes) in bytes, as Apache and Caddy
	 * take it.
	 */
	private static function bytesOf(string $size): int
	{
		if (1 !== \preg_match('~^(\d+)\s*([KMG]?)B?$~i', \trim($size), $m)) {
			throw new InvalidArgumentException(\sprintf('"%s" is not a size.', $size));
		}

		return (int) $m[1] * match (\strtoupper($m[2])) {
			'K'     => 1024,
			'M'     => 1024 ** 2,
			'G'     => 1024 ** 3,
			default => 1,
		};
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
		$checks = '';

		foreach (new CiCheckStepsCollect()->dispatch()->steps() as $step) {
			$checks .= "\n\n" . $step->toGithubYaml();
		}

		$plan->add(new DeployFile(
			'.github' . DS . 'workflows' . DS . 'ci.yml',
			DeployTemplates::render('github.workflow.yml', [
				'project'        => (string) Settings::get('oz.config', 'OZ_PROJECT_NAME', 'ozone'),
				'branch'         => $this->branch,
				'php_version'    => Requirements::minPhpVersion(),
				'php_extensions' => \implode(', ', Requirements::extensions()),
				'check_steps'    => $checks,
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
		return self::sitePath('nginx', self::serverName($scope_name));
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
	 * @param bool                                                                          $brotli whether
	 *        it compresses with brotli too ({@see self::nginxCompression()})
	 * @param null|string                                                                   $listen what
	 *        it listens on in place of port 80 ({@see self::nginxListen()})
	 */
	public static function sharedVhost(
		string $server_name,
		string $project,
		string $max_body,
		array $served,
		bool $brotli = true,
		?string $listen = null
	): string {
		return DeployTemplates::render('nginx.vhost.shared.conf', [
			'listen'        => self::nginxListen($listen),
			'project'       => $project,
			'server_name'   => $server_name,
			'max_body_size' => $max_body,
			'locations'     => self::sharedLocations($served),
			'acme_webroot'  => Provisioner::ACME_WEBROOT,
			'compression'   => self::nginxCompression($brotli),
		]);
	}

	/**
	 * The `listen` lines of an nginx site: port 80 on every address, IPv4 and IPv6, by default; what
	 * `--listen` names otherwise ({@see self::listenParts()}), a port alone on every address.
	 */
	public static function nginxListen(?string $listen): string
	{
		[$address, $port] = null === $listen ? [null, 80] : self::listenParts($listen);

		if (null !== $address) {
			return "\tlisten {$address}:{$port};";
		}

		return "\tlisten {$port};\n\tlisten [::]:{$port};";
	}

	/**
	 * The paths of a scope's document root served as files: `static` and those a plugin adds
	 * ({@see PublicPrefixesCollect}).
	 *
	 * @return list<string>
	 */
	public static function publicPrefixes(): array
	{
		return new PublicPrefixesCollect()->dispatch()->prefixes();
	}

	/**
	 * The nginx locations serving the public prefixes of a scope at its host's root, each line
	 * indented by `$indent`.
	 */
	private static function nginxPublicLocations(string $indent = "\t"): string
	{
		$cache  = self::PUBLIC_CACHE_CONTROL;
		$blocks = [];

		foreach (self::publicPrefixes() as $prefix) {
			$blocks[] = \implode("\n", \array_map(
				static fn (string $line): string => '' === $line ? '' : $indent . $line,
				[
					"location /{$prefix}/ {",
					"\t# A link points outside the document root, so nginx has to be told to follow it.",
					"\tdisable_symlinks off;",
					"\tadd_header Cache-Control \"{$cache}\";",
					"\ttry_files \$uri =404;",
					'}',
				]
			));
		}

		return \implode("\n\n", $blocks);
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

		$text  = '';
		$cache = self::PUBLIC_CACHE_CONTROL;

		foreach ($served as $one) {
			$root = \rtrim($one['document_root'], '/');
			$sock = 'unix:' . self::fpmSocket($one['pool']);

			if ('' === $one['path']) {
				$text .= <<<NGINX
						# The "{$one['scope']}" scope, at the root.
						root {$root};
						index index.php;

						# /robots.txt is OZone's route, even where a file of that name was left in the document root.
						location = /robots.txt {
							rewrite ^ /index.php last;
						}

					NGINX;

				$text .= "\n" . self::nginxPublicLocations() . "\n\n";
				$text .= <<<NGINX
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


				NGINX;

			foreach (self::publicPrefixes() as $prefix) {
				$text .= <<<NGINX
						location ^~ {$path}/{$prefix}/ {
							alias {$root}/{$prefix}/;
							disable_symlinks off;
							add_header Cache-Control "{$cache}";
						}


					NGINX;
			}

			$text .= <<<NGINX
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
