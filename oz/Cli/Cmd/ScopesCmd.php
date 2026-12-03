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

use Kli\Kli;
use Kli\KliArgs;
use Override;
use OZONE\Core\App\Context;
use OZONE\Core\App\Settings;
use OZONE\Core\Cli\Command;
use OZONE\Core\Cli\Utils\Utils;
use OZONE\Core\FS\FilesManager;
use OZONE\Core\FS\FS;
use OZONE\Core\FS\Templates;
use OZONE\Core\Scopes\ScopeKind;
use OZONE\Core\Scopes\StateLayout;

/**
 * Class ScopesCmd.
 */
final class ScopesCmd extends Command
{
	/**
	 * Adds new scope.
	 *
	 * @param array $options keys: api (bool), name, origin, path (optional, '' for the origin's root),
	 *                       project_name, namespace, app_class
	 */
	public static function addScope(
		Kli $cli,
		FilesManager $fm,
		array $options
	): void {
		$scope_name      = $options['name'];
		$origin          = $options['origin'];

		// The authoritative rule, which the option's pattern only catches the shape of: a reserved
		// name would give the scope the application's state directory, or the plugins' one.
		$fault = StateLayout::scopeNameFault($scope_name);

		if (null !== $fault) {
			$cli->error($fault);

			return;
		}

		$use_api_context = $options['api'];
		$project_name    = $options['project_name'];
		$namespace       = $options['namespace'];
		$app_class       = $options['app_class'];

		// The project root, captured before anything walks $fm: cd() moves a FilesManager in place.
		$project_root = $fm->getRoot();

		$private_abs_folder = $fm->resolve('scopes' . DS . $scope_name);
		$public_abs_folder  = $fm->resolve('public' . DS . $scope_name);

		// An existing folder is only acceptable when it is an empty directory: the scope is otherwise
		// already there, and scaffolding over it would overwrite its settings and entry point.
		// The resolved paths, not the bare scope name: asserting `$scope_name` used to look for
		// `{project}/{scope}`, a path that never exists, so the guard reported a missing directory
		// instead of an existing scope -- and never actually checked that it was empty.
		foreach ([$private_abs_folder, $public_abs_folder] as $folder) {
			if (!\file_exists($folder)) {
				continue;
			}

			if (!\is_dir($folder) || !self::isEmptyDir($folder)) {
				$cli->error(\sprintf(
					'The scope "%s" already exists: "%s" is not an empty directory.'
						. ' Remove it first, or choose another name.',
					$scope_name,
					$folder
				));

				return;
			}
		}

		$path            = (string) ($options['path'] ?? '');
		$settings_inject = Settings::genExportInfo('oz.request', [
			'OZ_DEFAULT_ORIGIN' => $origin,
			...('' === $path ? [] : ['OZ_SCOPE_PATH' => $path]),
		]);

		$inject = [
			'oz_project_namespace'      => $namespace,
			'oz_project_app_class_name' => $app_class,
			'oz_scope_name'             => $scope_name,
			'oz_use_api_context'        => $use_api_context,
		];

		$oz_request  = Templates::compile('oz://~core~/gen/settings.info.blate', $settings_inject);
		$scope_index = Templates::compile('oz://~core~/gen/scope.index.blate', $inject);

		$tpl_folder = Templates::OZ_TEMPLATE_DIR;

		$private_structure = [
			'settings'  => [
				'type'     => 'dir',
				'children' => [
					'oz.request.php' => [
						'type'    => 'file',
						'content' => $oz_request,
					],
				],
			],
			'templates' => [
				'type'     => 'dir',
				'children' => [
					'.keep' => [
						'type' => 'file',
					],
				],
			],
			'.htaccess' => [
				'type'    => 'file',
				'content' => 'deny from all',
			],
			// Whether the scope serves the API or the web, for what needs to know it without serving
			// the scope: its build, a call into it from another scope.
			ScopeKind::RECORD_FILE => [
				'type'    => 'file',
				'content' => ($use_api_context ? ScopeKind::API : ScopeKind::WEB)->record(),
			],
		];
		$public_structures = [
			'index.php'   => [
				'type'    => 'file',
				'content' => $scope_index,
			],
			// No robots.txt: `/robots.txt` is a route, and a file here would only be a copy that can
			// fall out of step with what the route answers.
			'favicon.ico' => [
				'type' => 'file',
				'copy' => $tpl_folder . 'gen/favicon.ico',
			],
			'.htaccess'   => [
				'type' => 'file',
				'copy' => $tpl_folder . ($use_api_context ? 'gen/api.htaccess' : 'gen/web.htaccess'),
			],
		];

		$fm->cd($private_abs_folder, true)
			->apply($private_structure);

		$fm->cd($public_abs_folder, true)
			->apply($public_structures);

		// The scope's state directories, and the symlink its web root follows to the public files.
		$project    = FS::from($project_root);
		StateLayout::ensureAt($project, $scope_name);
		$link_state = StateLayout::linkAt($project, $scope_name, $public_abs_folder);

		$cli
			->success(\sprintf('Scope "%s" added to project "%s".', $scope_name, $project_name))
			->info(\sprintf('- Private folder: %s', $private_abs_folder))
			->info(\sprintf('- Public folder: %s', $public_abs_folder));

		if ('blocked' === $link_state) {
			$cli->error(\sprintf(
				'- Could not link %s%sstatic: something already exists there.',
				$public_abs_folder,
				DS
			), true, null);
		} else {
			$cli->info(\sprintf(
				'- Public files: %s (linked from %s%sstatic)',
				StateLayout::dirAt($project, StateLayout::PUBLIC_FILES, $scope_name)->getRoot(),
				$public_abs_folder,
				DS
			));
		}
	}

	#[Override]
	protected function describe(): void
	{
		$this->description('Manage your ozone project scopes.');
		// https://stackoverflow.com/questions/37232382/what-is-protocol-and-host-combined-called
		$host_label = '(?:[a-zA-Z0-9]|[a-zA-Z0-9][a-zA-Z0-9\-]*[a-zA-Z0-9])';
		$origin_reg = '~^https?://' . $host_label . '(?:\.' . $host_label . ')*(?::\d+)?$~';

		// action: add web client
		$add = $this->action('add', 'Add new scope to your project.');
		$add->option('name', 'n', [], 1)
			->required()
			->prompt(true, 'The scope name')
			->description('The scope name.')
			->string()
			->pattern(
				StateLayout::SLUG_PATTERN,
				'"%s" is not a valid scope name: lowercase letters, digits and dashes only.'
			);
		$add->option('origin', 'o', [], 2)
			->required()
			->prompt(true, 'The scope url origin')
			->description('The scope url origin.')
			->string()
			->pattern($origin_reg, '"%s" is not a valid origin.')
			->def('http://localhost');
		$add->option('path', 'p')
			->description('The path the scope is served at on its origin, such as /api; its root by default.')
			->string()
			->pattern(Context::SCOPE_PATH_PATTERN, '"%s" is not a path of plain segments such as /api.')
			->def('');
		$add->option('api', 'a')
			->required()
			->prompt(true, 'Use api context?')
			->description('Define if the scope should run in api context or not.')
			->bool()
			->def(false);

		self::withJsonSupport($add);

		$add->handler($this->add(...));
	}

	/**
	 * Whether a directory holds nothing.
	 */
	private static function isEmptyDir(string $dir): bool
	{
		return \array_all(
			\scandir($dir) ?: [],
			static fn (string $entry): bool => '.' === $entry || '..' === $entry
		);
	}

	/**
	 * Adds new scope.
	 */
	private function add(KliArgs $args): void
	{
		Utils::assertProjectLoaded();

		$origin          = $args->get('origin');
		$path            = (string) $args->get('path');
		$scope_name      = $args->get('name');
		$use_api_context = $args->get('api');

		$project_name = Settings::get('oz.config', 'OZ_PROJECT_NAME');
		$namespace    = Settings::get('oz.config', 'OZ_PROJECT_NAMESPACE');
		$class_name   = Settings::get('oz.config', 'OZ_PROJECT_APP_CLASS_NAME');

		$fm = app()->getProjectDir();

		self::addScope(
			$this->getCli(),
			$fm,
			[
				'api'          => $use_api_context,
				'name'         => $scope_name,
				'origin'       => $origin,
				'path'         => $path,
				'project_name' => $project_name,
				'namespace'    => $namespace,
				'app_class'    => $class_name,
			]
		);

		if ($args->get('json')) {
			// a fresh files manager: addScope() moved $fm
			$project = app()->getProjectDir();

			$this->getCli()->writeJson([
				'scope'   => $scope_name,
				'origin'  => $origin,
				'path'    => $path,
				'api'     => (bool) $use_api_context,
				'private' => $project->resolve('scopes' . DS . $scope_name),
				'public'  => $project->resolve('public' . DS . $scope_name),
			]);
		}
	}
}
