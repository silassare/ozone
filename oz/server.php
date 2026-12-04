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

/**
 * The router of PHP's built-in server, as `oz project serve` runs it.
 *
 * With a routing table (`OZ_SERVER_ROUTES`, a JSON file `oz project serve` writes), each request
 * goes to the scope whose origin host and path (`OZ_SCOPE_PATH`) it is under, as a web server
 * mounting each scope at its path hands it its entry point: `SCRIPT_NAME` is `<path>/index.php`,
 * which is what a request's base path is read off, and a file of the scope's public directory is
 * served as it is. One server then answers every scope of a project. Without one, the request goes
 * to the document root's entry, or to `<root>/<first segment>/index.php` where there is one.
 */
$cli_server_router = (new class {
	/** What must never be served as a file. */
	private const array BLACKLIST = [
		'~\.ht(pass|access)~', // htaccess files
		'~/ozone.*\.log$~', // ozone log files
		'~/\.git/~', // git files
		'~/\.svn/~', // svn files
	];

	public string $index_file;

	/**
	 * Run: false where PHP's server serves the file itself, true where the entry runs.
	 */
	public function run(): bool
	{
		// ProjectCmd::SERVER_ROUTES_ENV: no autoloader runs yet to read it from there.
		$table = \getenv('OZ_SERVER_ROUTES');

		if (\is_string($table) && '' !== $table) {
			return $this->routed($table);
		}

		$root        = $_SERVER['DOCUMENT_ROOT'];
		$request_uri = $_SERVER['REQUEST_URI'];

		// php cli server check
		if (\PHP_SAPI === 'cli-server') {
			// To help the built-in PHP dev server, check if the request was actually for
			// something which should probably be served as a static file
			$url  = \parse_url($request_uri);
			$file = $root . $url['path'];

			// /robots.txt is OZone's route, even where a file of that name was left in the document root
			$routed = '/robots.txt' === $url['path'];

			// let the server handle static file if not blacklisted
			if (!self::blacklisted($file) && !$routed && \file_exists($file)) {
				return false;
			}
		}

		$sub        = \explode('/', $request_uri)[1] ?? '';
		$index_file = '';

		if ('' !== $sub) {
			$scoped = $root . \DIRECTORY_SEPARATOR . $sub . \DIRECTORY_SEPARATOR . 'index.php';

			if (\is_file($scoped)) {
				$index_file = $scoped;
			}
		}

		if ('' === $index_file) {
			$index_file = $root . \DIRECTORY_SEPARATOR . 'index.php';

			if (!\is_file($index_file)) {
				self::notFound('Requested resource not found: ' . $request_uri);
			}
		}

		$this->index_file = $index_file;

		return true;
	}

	/**
	 * Log to console.
	 */
	public function log($message): void
	{
		$stderr = \fopen('php://stderr', 'w+b');
		\fwrite($stderr, $message);
		\fclose($stderr);
	}

	/**
	 * Routes a request through the table: to a file of its scope, or to its scope's entry.
	 */
	private function routed(string $table_file): bool
	{
		$table  = \json_decode((string) \file_get_contents($table_file), true, 512, \JSON_THROW_ON_ERROR);
		$path   = \parse_url($_SERVER['REQUEST_URI'] ?? '/', \PHP_URL_PATH) ?: '/';
		$host   = \strtolower((string) \preg_replace('~:\d+$~', '', $_SERVER['HTTP_HOST'] ?? ''));
		$route  = self::routeOf($table['routes'], $host, $path);

		if (null === $route) {
			$answered = \array_map(
				static fn (array $one): string => ($one['host'] ?? '*') . $one['path'] . '/ (' . $one['scope'] . ')',
				$table['routes']
			);

			self::notFound(\sprintf(
				'No scope of this server answers %s%s. It answers: %s.',
				$host,
				$path,
				\implode(', ', $answered)
			));
		}

		$root    = $route['root'];
		$below   = (string) \substr($path, \strlen($route['path']));
		$decoded = \rawurldecode($below);
		$file    = $root . $decoded;

		// A file of the scope's public directory, never one above it, nor the entry itself, nor
		// /robots.txt, which is OZone's route. Above is told by the path, as a web server normalising
		// it does, and not by where the file resolves: the public files are links into the state
		// directory (`oz project link`), and are the scope's all the same.
		if (
			!\in_array('..', \explode('/', \str_replace('\\', '/', $decoded)), true)
			&& !\str_contains($decoded, "\0")
			&& \is_file($file)
			&& !self::blacklisted($file)
			&& '/robots.txt' !== $below
			&& 'php' !== \strtolower(\pathinfo($file, \PATHINFO_EXTENSION))
		) {
			// Where the scope is the server's own document root, the server sends it, as it always did.
			if ('' === $route['path'] && \realpath($root) === \realpath($_SERVER['DOCUMENT_ROOT'])) {
				return false;
			}

			self::sendFile($file, $table['mimes']);
		}

		$entry = $root . \DIRECTORY_SEPARATOR . 'index.php';

		if (!\is_file($entry)) {
			self::notFound(\sprintf('The scope "%s" has no entry at %s.', $route['scope'], $entry));
		}

		// As a web server mounting the scope at its path reports it.
		$_SERVER['SCRIPT_NAME']     = $route['path'] . '/index.php';
		$_SERVER['SCRIPT_FILENAME'] = $entry;
		$_SERVER['PHP_SELF']        = $route['path'] . '/index.php' . $below;

		$this->index_file = $entry;

		return true;
	}

	/**
	 * The route a request goes to: of its host, or of any host, the one whose path is the longest
	 * the request's is under, a route naming its host before one naming none.
	 *
	 * @param list<array{scope: string, host: null|string, path: string, root: string}> $routes
	 *
	 * @return null|array{scope: string, host: null|string, path: string, root: string}
	 */
	private static function routeOf(array $routes, string $host, string $path): ?array
	{
		$found = null;
		$rank  = -1;

		foreach ($routes as $route) {
			if (null !== $route['host'] && $route['host'] !== $host) {
				continue;
			}

			$under = '' === $route['path'] || $path === $route['path'] || \str_starts_with($path, $route['path'] . '/');
			$score = \strlen($route['path']) * 2 + (null === $route['host'] ? 0 : 1);

			if ($under && $score > $rank) {
				$found = $route;
				$rank  = $score;
			}
		}

		return $found;
	}

	/**
	 * Sends a file of a scope's public directory, typed by its extension, and ends the request.
	 *
	 * @param array<string, string> $mimes
	 */
	private static function sendFile(string $file, array $mimes): never
	{
		$ext = \strtolower(\pathinfo($file, \PATHINFO_EXTENSION));

		\header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
		\header('Content-Length: ' . \filesize($file));
		\readfile($file);

		exit(0);
	}

	/**
	 * Whether a file must never be served as it is.
	 */
	private static function blacklisted(string $file): bool
	{
		foreach (self::BLACKLIST as $pattern) {
			if (\preg_match($pattern, $file)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Answers 404 with a reason, and ends the request.
	 */
	private static function notFound(string $why): never
	{
		\header('HTTP/1.1 404 Not Found', true, 404);
		echo $why;

		exit(1);
	}
});

if (!$cli_server_router->run()) {
	$cli_server_router->log("\tHandler: php" . \PHP_EOL);

	return false;
}

$cli_server_router->log("\tHandler: ozone" . \PHP_EOL);

require_once $cli_server_router->index_file;
