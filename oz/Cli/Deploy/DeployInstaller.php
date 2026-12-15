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

use OZONE\Core\Cli\Server\Enums\PackageManager;
use OZONE\Core\Cli\Server\Interfaces\HostInterface;
use OZONE\Core\Cli\Server\LocalHost;
use OZONE\Core\Exceptions\RuntimeException;

/**
 * Class DeployInstaller.
 *
 * Installs on a server the files `oz deploy init --target=bare` wrote into the project's `deploy/`
 * directory -- as they are there, reviewed and committed, hand edits included: the web server's
 * sites, the PHP-FPM pools and ini, the systemd units, logrotate.
 *
 * A file is written only where it differs from the one installed, and said "unchanged" otherwise,
 * so a second run changes nothing and says so. Only what changed is reloaded, a web server after its
 * configuration passed its own check; a check that fails puts that web server's files back as they
 * were and fails the install, so the next reload or reboot does not load what was refused.
 *
 * The layouts are Debian's and Alpine's, the ones `oz server provision` is tested on.
 */
final readonly class DeployInstaller
{
	public const string KIND_NGINX     = 'nginx';
	public const string KIND_APACHE    = 'apache';
	public const string KIND_CADDY     = 'caddy';
	public const string KIND_FPM       = 'php-fpm';
	public const string KIND_PHP       = 'php';
	public const string KIND_SYSTEMD   = 'systemd';
	public const string KIND_LOGROTATE = 'logrotate';

	/** The kinds of file, by the directory of `deploy/` `oz deploy init` writes them in. */
	public const array KINDS = [
		self::KIND_NGINX,
		self::KIND_APACHE,
		self::KIND_CADDY,
		self::KIND_FPM,
		self::KIND_PHP,
		self::KIND_SYSTEMD,
		self::KIND_LOGROTATE,
	];

	/** Where Caddy's sites are imported from (`import /etc/caddy/sites/*.caddy`). */
	public const string CADDY_SITES_DIR = '/etc/caddy/sites';

	/**
	 * @param PackageManager $manager the server's, which decides its layout: apt or apk
	 * @param string         $source  the directory `oz deploy init` wrote into (the project's `deploy/`)
	 * @param string         $prefix  a directory every target is put under instead of `/`, for a
	 *                                server's tree prepared elsewhere; empty on a server
	 */
	public function __construct(
		private PackageManager $manager,
		private string $source,
		private string $prefix = '',
	) {
		if (PackageManager::APT !== $manager && PackageManager::APK !== $manager) {
			throw new RuntimeException(\sprintf(
				'oz deploy install knows the layouts of Debian (apt) and Alpine (apk), not of a server using %s:'
					. ' install the files of %s by hand, where their headers say.',
				$manager->value,
				$source
			));
		}
	}

	/**
	 * Every file to install, from the source directory, in a stable order.
	 *
	 * @return list<array{kind: string, source: string, target: string, link: null|string, content: string}>
	 */
	public function files(): array
	{
		$files = [];

		foreach (self::KINDS as $kind) {
			$dir = \rtrim($this->source, DS) . DS . $kind;

			if (!\is_dir($dir)) {
				continue;
			}

			$names = \array_values(\array_filter(
				\scandir($dir) ?: [],
				static fn (string $name): bool => '.' !== $name[0] && \is_file($dir . DS . $name)
			));

			\sort($names);

			foreach ($names as $name) {
				[$target, $link] = $this->targetOf($kind, $name);
				$content         = \file_get_contents($dir . DS . $name);

				if (false === $content) {
					throw new RuntimeException(\sprintf('Unable to read "%s".', $dir . DS . $name));
				}

				$files[] = [
					'kind'    => $kind,
					'source'  => $kind . DS . $name,
					'target'  => $this->prefix . $target,
					'link'    => null === $link ? null : $this->prefix . $link,
					'content' => $content,
				];
			}
		}

		return $files;
	}

	/**
	 * Installs the files on the host, then reloads what changed; with `$dry_run`, says what would
	 * change and how, and touches nothing.
	 *
	 * @return array{
	 *     files: list<array{kind: string, source: string, target: string, state: string, diff: null|string}>,
	 *     changed: int,
	 *     reloads: list<array{kind: string, command: string, ok: bool, output: string}>,
	 *     failed: null|array{kind: string, command: string, output: string}
	 * }
	 */
	public function install(HostInterface $host, bool $dry_run = false): array
	{
		$report   = [];
		$changed  = [];
		$previous = [];

		foreach ($this->files() as $file) {
			$installed = $host->readFile($file['target']);
			$linked    = null === $file['link'] || $host->readLink($file['link']) === $file['target'];
			$same      = $installed === $file['content'];
			$state     = $same && $linked ? 'unchanged' : ($dry_run ? 'would-write' : 'written');

			if ('unchanged' !== $state) {
				$changed[$file['kind']][] = $file;

				if (!$dry_run) {
					$previous[$file['target']] = $installed;

					$this->write($host, $file, $same);
				}
			}

			$report[] = [
				'kind'   => $file['kind'],
				'source' => $file['source'],
				'target' => $file['target'],
				'state'  => $state,
				'diff'   => $same ? null : self::diff($installed ?? '', $file['content'], $file['target']),
			];
		}

		$answer = ['files' => $report, 'changed' => \count($previous), 'reloads' => [], 'failed' => null];

		if ($dry_run) {
			$answer['changed'] = \array_sum(\array_map(\count(...), $changed));

			foreach ($this->reloads($changed) as [$kind, $command]) {
				$answer['reloads'][] = ['kind' => $kind, 'command' => $command, 'ok' => true, 'output' => ''];
			}

			return $answer;
		}

		foreach ($this->reloads($changed) as [$kind, $command, $is_check]) {
			$output = '';
			$ok     = 0 === $host->run($command, $output);

			$answer['reloads'][] = ['kind' => $kind, 'command' => $command, 'ok' => $ok, 'output' => \trim($output)];

			if ($ok) {
				continue;
			}

			// A configuration its own server refused is not left to be loaded at the next reload.
			if ($is_check) {
				foreach ($changed[$kind] as $file) {
					$this->putBack($host, $file, $previous[$file['target']] ?? null);
				}
			}

			$answer['failed'] = ['kind' => $kind, 'command' => $command, 'output' => \trim($output)];

			break;
		}

		return $answer;
	}

	/**
	 * What to run for what changed, in order: `[kind, command, is_check]`. A check comes before the
	 * reload it guards, and failing it stops the rest.
	 *
	 * @param array<string, list<array{kind: string, source: string, target: string, link: null|string, content: string}>> $changed
	 *
	 * @return list<array{0: string, 1: string, 2: bool}>
	 */
	private function reloads(array $changed): array
	{
		$run = [];

		if (isset($changed[self::KIND_SYSTEMD])) {
			$run[] = [self::KIND_SYSTEMD, 'systemctl daemon-reload', false];

			$names = \array_map(static fn (array $file): string => \basename($file['target']), $changed[self::KIND_SYSTEMD]);

			foreach ($names as $name) {
				$stem = (string) \preg_replace('~\.(service|timer)$~', '', $name);

				if (\str_ends_with($name, '.timer')) {
					$run[] = [self::KIND_SYSTEMD, \sprintf('systemctl enable --now %s', \escapeshellarg($name)), false];
				} elseif (\str_ends_with($stem, '@')) {
					// A template: its instances, the ones running, restarted; how many is the operator's.
					$run[] = [
						self::KIND_SYSTEMD,
						\sprintf('systemctl try-restart %s', \escapeshellarg($stem . '*.service')),
						false,
					];
				} elseif (!\in_array($stem . '.timer', self::installedNames($this->files(), self::KIND_SYSTEMD), true)) {
					// A service of its own, not one a timer starts.
					$run[] = [
						self::KIND_SYSTEMD,
						\sprintf('systemctl enable %1$s && systemctl restart %1$s', \escapeshellarg($name)),
						false,
					];
				}
			}
		}

		$fpm = \escapeshellarg($this->manager->phpFpmService());

		// The preload ini is read when PHP-FPM starts, a pool at a reload.
		if (isset($changed[self::KIND_PHP])) {
			$run[] = [self::KIND_PHP, \sprintf('systemctl restart %s', $fpm), false];
		} elseif (isset($changed[self::KIND_FPM])) {
			$run[] = [self::KIND_FPM, \sprintf('systemctl reload %s', $fpm), false];
		}

		if (isset($changed[self::KIND_NGINX])) {
			$run[] = [self::KIND_NGINX, 'nginx -t', true];
			$run[] = [self::KIND_NGINX, 'systemctl reload nginx', false];
		}

		if (isset($changed[self::KIND_APACHE])) {
			$run[] = [self::KIND_APACHE, 'apachectl configtest', true];
			$run[] = [self::KIND_APACHE, 'systemctl reload apache2', false];
		}

		if (isset($changed[self::KIND_CADDY])) {
			$run[] = [self::KIND_CADDY, 'caddy validate --config /etc/caddy/Caddyfile', true];
			$run[] = [self::KIND_CADDY, 'systemctl reload caddy', false];
		}

		return $run;
	}

	/**
	 * Where a file of a kind is installed on this layout, and the link enabling it, if any.
	 *
	 * @return array{0: string, 1: null|string}
	 */
	private function targetOf(string $kind, string $name): array
	{
		$apt = PackageManager::APT === $this->manager;

		return match ($kind) {
			self::KIND_NGINX     => $apt
				? ['/etc/nginx/sites-available/' . $name, '/etc/nginx/sites-enabled/' . $name]
				: ['/etc/nginx/http.d/' . $name, null],
			self::KIND_APACHE    => $apt
				? ['/etc/apache2/sites-available/' . $name, '/etc/apache2/sites-enabled/' . $name]
				: ['/etc/apache2/conf.d/' . $name, null],
			self::KIND_CADDY     => [self::CADDY_SITES_DIR . '/' . $name, null],
			self::KIND_FPM       => [$this->manager->phpFpmPoolDir() . '/' . $name, null],
			// Last, so what it sets is not set again by another ini.
			self::KIND_PHP       => [$this->manager->phpFpmIniDir() . '/99-' . $name, null],
			self::KIND_SYSTEMD   => ['/etc/systemd/system/' . $name, null],
			self::KIND_LOGROTATE => ['/etc/logrotate.d/' . $name, null],
			default              => throw new RuntimeException(\sprintf('Unknown kind of file "%s".', $kind)),
		};
	}

	/**
	 * @param array{kind: string, source: string, target: string, link: null|string, content: string} $file
	 */
	private function write(HostInterface $host, array $file, bool $content_same): void
	{
		if (!$content_same) {
			$host->run(\sprintf('mkdir -p %s', \escapeshellarg(\dirname($file['target']))));

			if (!$host->writeFile($file['target'], $file['content'])) {
				throw new RuntimeException(\sprintf('Unable to write %s on %s.', $file['target'], $host->describe()));
			}
		}

		if (null !== $file['link']) {
			$output = '';
			$code   = $host->run(\sprintf(
				'mkdir -p %1$s && ln -sfn %2$s %3$s',
				\escapeshellarg(\dirname($file['link'])),
				\escapeshellarg($file['target']),
				\escapeshellarg($file['link'])
			), $output);

			if (0 !== $code) {
				throw new RuntimeException(\sprintf('Unable to link %s on %s: %s', $file['link'], $host->describe(), $output));
			}
		}
	}

	/**
	 * Puts a file back as it was before the install: its old content, or no file (and no link) where
	 * there was none.
	 *
	 * @param array{kind: string, source: string, target: string, link: null|string, content: string} $file
	 */
	private function putBack(HostInterface $host, array $file, ?string $before): void
	{
		if (null !== $before) {
			$host->writeFile($file['target'], $before);

			return;
		}

		$host->run(\sprintf(
			'rm -f %s%s',
			\escapeshellarg($file['target']),
			null === $file['link'] ? '' : ' ' . \escapeshellarg($file['link'])
		));
	}

	/**
	 * The names installed for a kind.
	 *
	 * @param list<array{kind: string, source: string, target: string, link: null|string, content: string}> $files
	 *
	 * @return list<string>
	 */
	private static function installedNames(array $files, string $kind): array
	{
		return \array_values(\array_map(
			static fn (array $file): string => \basename($file['target']),
			\array_filter($files, static fn (array $file): bool => $kind === $file['kind'])
		));
	}

	/**
	 * A unified diff from what is installed to what would be, made by this machine's `diff`.
	 */
	private static function diff(string $from, string $to, string $label): string
	{
		$dir = \sys_get_temp_dir();
		$a   = (string) \tempnam($dir, 'oz_diff_');
		$b   = (string) \tempnam($dir, 'oz_diff_');

		try {
			\file_put_contents($a, $from);
			\file_put_contents($b, $to);

			$output = '';

			new LocalHost()->run(\sprintf(
				'diff -u --label %1$s --label %2$s %3$s %4$s',
				\escapeshellarg($label . ' (installed)'),
				\escapeshellarg($label),
				\escapeshellarg($a),
				\escapeshellarg($b)
			), $output);

			return $output;
		} finally {
			@\unlink($a);
			@\unlink($b);
		}
	}
}
