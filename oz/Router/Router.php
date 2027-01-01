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

namespace OZONE\Core\Router;

use InvalidArgumentException;
use OZONE\Core\App\Context;
use OZONE\Core\Domains\CustomDomains;
use OZONE\Core\App\Settings;
use OZONE\Core\Exceptions\BadRequestException;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\NotFoundException;
use OZONE\Core\Forms\FormDataClean;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Http\Response;
use OZONE\Core\Router\Events\RouteBeforeRun;
use OZONE\Core\Router\Events\RouteFound;
use OZONE\Core\Router\Events\RouteMethodNotAllowed;
use OZONE\Core\Router\Events\RouteNotFound;
use OZONE\Core\Router\Interfaces\RouteProviderInterface;
use Throwable;

/**
 * Class Router.
 */
final class Router
{
	private array $allowed_methods = [
		'CONNECT' => 1,
		'DELETE'  => 1,
		'GET'     => 1,
		'HEAD'    => 1,
		'OPTIONS' => 1,
		'PATCH'   => 1,
		'POST'    => 1,
		'PUT'     => 1,
		'TRACE'   => 1,
	];

	private ?RouteGroup $current_group = null;

	/**
	 * @var Route[]
	 */
	private array $static_routes = [];

	/**
	 * @var Route[]
	 */
	private array $dynamic_routes = [];

	/**
	 * Whether both route arrays are already sorted by priority.
	 */
	private bool $ordered = false;

	/**
	 * @var array<string, string>
	 */
	private array $global_params = [];

	/**
	 * @var array<string, callable(Context):(null|numeric|string)>
	 */
	private array $global_params_providers = [];

	/**
	 * The enabled route providers given to {@see registerProviders()}, in order.
	 *
	 * @var array<class-string<RouteProviderInterface>, true>
	 */
	private array $providers = [];

	/**
	 * The route providers registered so far.
	 *
	 * @var array<string, true>
	 */
	private array $registered = [];

	/**
	 * The route providers that do more than map routes: see {@see RouteTable::getEagerProviders()}.
	 *
	 * @var array<string, true>
	 */
	private array $eager = [];

	/**
	 * The group the route providers map their routes in.
	 */
	private ?RouteGroup $providers_group = null;

	/**
	 * The route provider whose routes are being mapped: '' outside of one.
	 */
	private string $source = '';

	/**
	 * The routes of each source, in the order it mapped them: a route is identified across routers
	 * by its source and its position there.
	 *
	 * @var array<string, list<Route>>
	 */
	private array $sources = [];

	/**
	 * The table routing requests while not every provider is registered.
	 */
	private ?RouteTable $table = null;

	/**
	 * Whether every provider given to {@see registerProviders()} is registered.
	 */
	private bool $all_registered = true;

	/**
	 * Whether {@see applyRefiners()} ran: a provider registered after it has its refiners run then.
	 */
	private bool $refiners_applied = false;

	/**
	 * Router constructor.
	 */
	public function __construct() {}

	/**
	 * Create a new route group.
	 *
	 * @param callable(Router, RouteGroup):void $factory
	 */
	public function group(string $path, callable $factory): RouteGroup
	{
		$group = new RouteGroup($path, $this->current_group);

		$this->current_group = $group;

		$factory($this, $group);

		$this->current_group = $group->getParent();

		return $group;
	}

	/**
	 * Gets global parameters.
	 *
	 * @return array<string, string>
	 */
	public function getGlobalParams(): array
	{
		return $this->global_params;
	}

	/**
	 * Add a global parameter provider.
	 *
	 * @param callable(Context):(null|numeric|string) $provider
	 */
	public function addGlobalParam(string $param, string $pattern, callable $provider): self
	{
		Route::assertParamPattern($param, $pattern);

		$this->global_params[$param]           = $pattern;
		$this->global_params_providers[$param] = $provider;

		return $this;
	}

	/**
	 * Gets a given global parameter value.
	 */
	public function getGlobalParamValue(Context $context, string $param): ?string
	{
		if (isset($this->global_params_providers[$param])) {
			$factory = $this->global_params_providers[$param];
			$value   = $factory($context);

			if (null === $value) {
				return null;
			}

			if (\is_string($value) || \is_numeric($value)) {
				return (string) $value;
			}

			throw new RuntimeException(\sprintf(
				'Declared provider for global route parameter "%s" should return "string" or "null" value type not: %s',
				$param,
				\get_debug_type($value)
			))->suspectCallable($factory);
		}

		return null;
	}

	/**
	 * Gets dynamic routes.
	 *
	 * Registers every route provider first.
	 *
	 * @return Route[]
	 */
	public function getDynamicRoutes(): array
	{
		$this->registerAll();
		$this->assertUniqueNames();

		return $this->dynamic_routes;
	}

	/**
	 * Gets static routes.
	 *
	 * Registers every route provider first.
	 *
	 * @return Route[]
	 */
	public function getStaticRoutes(): array
	{
		$this->registerAll();
		$this->assertUniqueNames();

		return $this->static_routes;
	}

	/**
	 * Gets all routes.
	 *
	 * Registers every route provider first.
	 *
	 * @return Route[]
	 */
	public function getRoutes(): array
	{
		$this->registerAll();
		$this->assertUniqueNames();

		$routes = $this->static_routes;

		foreach ($this->dynamic_routes as $route) {
			$routes[] = $route;
		}

		return $routes;
	}

	/**
	 * Builds route path.
	 *
	 * The path only: a route declaring a host may be on another one, which
	 * {@see buildRouteHost()} says.
	 */
	public function buildRoutePath(Context $context, string $route_name, array $params = []): string
	{
		return $this->requireRoute($route_name)->buildPath($context, $params);
	}

	/**
	 * Builds the host a URI of a route must name when it is not the host being served: null when
	 * the route declares no host, or its host is the request's own, so the URI keeps the request's.
	 *
	 * A host parameter not given takes its value from the host being served when the route matches
	 * that host: a link from a tenant's page to another page of the same tenant names no tenant.
	 *
	 * On an attached domain the host served is the one it is routed as
	 * ({@see CustomDomains::routingHost()}), so a link to the same tenant keeps the domain the
	 * visitor asked for.
	 */
	public function buildRouteHost(Context $context, string $route_name, array $params = []): ?string
	{
		$route = $this->requireRoute($route_name);

		if (null === $route->getHost()) {
			return null;
		}

		$served = CustomDomains::routingHost($context);
		$host   = $route->buildHost($context, $params + ($route->matchHost($served) ?? []));

		if (null === $host || 0 === \strcasecmp($host, $served)) {
			return null;
		}

		return $host;
	}

	/**
	 * Gets route with a given name.
	 *
	 * With a route table, the route's provider is registered when it is not yet.
	 */
	public function getRoute(string $name): ?Route
	{
		if (null !== $this->table && null !== ($at = $this->table->lookup($name))) {
			$route = $this->routeAt($at[0], $at[1]);

			if (null !== $route && $route->getName() === $name) {
				return $route;
			}

			$this->dropTable();
		}

		foreach ($this->static_routes as $route) {
			if ($route->getName() !== $name) {
				continue;
			}

			return $route;
		}

		foreach ($this->dynamic_routes as $route) {
			if ($route->getName() !== $name) {
				continue;
			}

			return $route;
		}

		return null;
	}

	/**
	 * Require a route by name.
	 *
	 * @param string $route_name The route name
	 */
	public function requireRoute(string $route_name): Route
	{
		$route = $this->getRoute($route_name);

		if (!$route) {
			throw new RuntimeException(\sprintf('There is no route named "%s".', $route_name));
		}

		return $route;
	}

	/**
	 * Finds the routes that match the given path, on the given host.
	 *
	 * With a route table, the matching route is found in the table and only its provider registered:
	 * the result then holds that route alone. `$all` registers every provider instead.
	 *
	 * A route declaring a host matches only a request to that host, so none when no host is given;
	 * a route declaring none matches any host.
	 *
	 * A HEAD request goes to the route a GET would: it asks for the same answer without its body. Only
	 * a route accepting HEAD and not GET, mapped to answer HEAD itself, comes before it.
	 *
	 * @param string      $method The request method
	 * @param string      $path   The request path
	 * @param bool        $all    True to stop searching when a route match
	 * @param null|string $host   The request host, without its port
	 */
	public function find(string $method, string $path, bool $all = false, ?string $host = null): RouteSearchResult
	{
		$method = \strtoupper($method);

		if ('HEAD' !== $method) {
			return $this->search($method, $path, $all, $host);
		}

		$own = $this->search('HEAD', $path, $all, $host);

		return RouteSearchStatus::FOUND === $own->status() ? $own : $this->search('GET', $path, $all, $host);
	}

	/**
	 * Handle the request in a given context.
	 *
	 * @param null|callable(RouteInfo):void $authenticator
	 *
	 * @throws ForbiddenException
	 * @throws InvalidFormException
	 * @throws Throwable
	 */
	public function handle(Context $context, ?callable $authenticator = null): void
	{
		$request = $context->getRequest();
		$uri     = $request->getUri();
		// An attached domain is routed as the host its pattern builds, so the pattern's routes match it.
		$result  = $this->find($request->getMethod(), $uri->getPath(), host: CustomDomains::routingHost($context));

		// A request a maintenance holds is let through by its route's authentication or not at all:
		// with no route to ask, it is answered as maintenance, before a listener of the two events
		// below can answer it otherwise (a page served for every unknown path, say).
		$hold = $context->maintenanceHold();

		if (null !== $hold && RouteSearchStatus::FOUND !== $result->status()) {
			throw $hold->refusal();
		}

		switch ($result->status()) {
			case RouteSearchStatus::NOT_FOUND:
				new RouteNotFound($context)->dispatch();

				break;

			case RouteSearchStatus::METHOD_NOT_ALLOWED:
				new RouteMethodNotAllowed($context)->dispatch();

				break;

			case RouteSearchStatus::FOUND:
				$route  = $result->foundRoute();
				$params = $result->foundRouteParams();
				$found  = static function () use ($context, $route, $params): void {
					new RouteFound($context, $route, $params)->dispatch();
				};

				if (null === $hold) {
					$found();
				} else {
					// Held: whether the request is let through is known only once the route's own
					// authentication has said who is asking, which the authenticator does and
					// screens. The event follows it, so no listener runs on a request answered as
					// maintenance, and still comes before the guards, as it promises.
					$authenticate  = $authenticator;
					$authenticator = static function (RouteInfo $ri) use ($authenticate, $found): void {
						null === $authenticate || $authenticate($ri);

						$found();
					};
				}

				$ri = new RouteInfo($context, $route, $params, $authenticator);

				if (!$ri->isIntercepted()) {
					$ri->checkRouteForm();
				}

				new RouteBeforeRun($ri)->dispatch();

				$this->runRoute($ri);

				break;
		}
	}

	/**
	 * Checks the form of the route a request goes to, without running the route
	 * ({@see Context::checkForm()}).
	 *
	 * @param null|callable(RouteInfo):void $authenticator
	 *
	 * @throws NotFoundException
	 * @throws BadRequestException
	 * @throws ForbiddenException
	 * @throws InvalidFormException
	 */
	public function checkForm(Context $context, ?callable $authenticator = null): FormDataClean
	{
		$request = $context->getRequest();
		$result  = $this->find(
			$request->getMethod(),
			$request->getUri()->getPath(),
			host: CustomDomains::routingHost($context)
		);

		if (RouteSearchStatus::FOUND !== $result->status()) {
			throw new NotFoundException();
		}

		$ri = new RouteInfo($context, $result->foundRoute(), $result->foundRouteParams(), $authenticator);

		if ($ri->isIntercepted()) {
			throw new BadRequestException('The route is answered by an interceptor and has no form to check.');
		}

		$ri->checkRouteForm();

		return $ri->getCleanFormData();
	}

	/**
	 * Registers, in the current group, the routes of the enabled providers of a route providers map
	 * (`oz.routes`, `oz.routes.api` or `oz.routes.web`).
	 *
	 * With a {@see RouteTable} compiled from the same providers, only the providers that do more than
	 * map routes (such as adding a global parameter) are registered now: each other one when a route
	 * of it is needed -- matched by {@see find()}, or looked up by name -- and all of them when the
	 * routes are listed ({@see getRoutes()}).
	 *
	 * @param array<string, bool> $providers provider class -> enabled
	 * @param null|RouteTable     $table     a table compiled from a router given the same providers
	 */
	public function registerProviders(array $providers, ?RouteTable $table = null): void
	{
		$this->providers_group = $this->current_group;

		foreach ($providers as $provider => $enabled) {
			if (!$enabled) {
				continue;
			}

			if (!\is_subclass_of($provider, RouteProviderInterface::class)) {
				throw new RuntimeException(
					\sprintf(
						'Route provider "%s" should implements "%s".',
						$provider,
						RouteProviderInterface::class
					)
				);
			}

			$this->providers[$provider] = true;
		}

		$this->all_registered = false;

		if (null === $table) {
			$this->registerAll();

			return;
		}

		$this->table = $table;

		foreach ($table->getEagerProviders() as $provider) {
			if (isset($this->providers[$provider])) {
				$this->registerProvider($provider);
			}
		}
	}

	/**
	 * Compiles this router's routes into a {@see RouteTable}, every provider registered.
	 *
	 * Meant for a router whose creation is complete: {@see RouterCreated} dispatched, its refiners
	 * and listeners run.
	 *
	 * @internal
	 */
	public function compileTable(): RouteTable
	{
		$this->registerAll();
		$this->assertUniqueNames();
		$this->ensureOrdered();

		$static  = [];
		$dynamic = [];
		$names   = [];

		foreach ($this->static_routes as $route) {
			$source  = $route->getSource();
			$ordinal = $route->getOrdinal();

			$static[$route->getPath()][] = [
				\array_fill_keys($route->getMethods(), 1),
				$source,
				$ordinal,
				$route->getHostRegExp(),
			];
			$names[$route->getName()] ??= [$source, $ordinal];
		}

		foreach ($this->dynamic_routes as $route) {
			$source  = $route->getSource();
			$ordinal = $route->getOrdinal();

			$dynamic[] = [
				$route->getRegExp(),
				\array_fill_keys($route->getMethods(), 1),
				$source,
				$ordinal,
				$route->getHostRegExp(),
			];
			$names[$route->getName()] ??= [$source, $ordinal];
		}

		return new RouteTable([
			'format'  => RouteTable::FORMAT,
			'eager'   => \array_keys($this->eager),
			'static'  => $static,
			'dynamic' => $dynamic,
			'names'   => $names,
		]);
	}

	/**
	 * Registers route.
	 *
	 * @param string|string[]         $methods
	 * @param null|RouteSharedOptions $parent  explicit parent; defaults to the current open group when null
	 */
	public function map(
		array|string $methods,
		callable|string $path,
		?callable $factory = null,
		?RouteSharedOptions $parent = null
	): RouteOptions {
		$parent ??= $this->current_group;

		if (\is_callable($path)) {
			$factory = $path;
			$path    = '';
		}

		if (!\is_array($methods)) {
			$methods = '*' === $methods ? \array_keys($this->allowed_methods) : [$methods];
		}

		if (empty($path) && !$parent) {
			throw new InvalidArgumentException('Route path cannot be empty when there is no parent.');
		}

		$methods_filtered = [];

		foreach ($methods as $method) {
			if (!\is_string($method) || !isset($this->allowed_methods[\strtoupper($method)])) {
				$allowed = \implode('|', \array_keys($this->allowed_methods));

				throw new InvalidArgumentException(\sprintf(
					'Invalid method name "%s" for route "%s", allowed methods: %s',
					$method,
					$path,
					$allowed
				));
			}

			$methods_filtered[] = \strtoupper($method);
		}

		if (!\is_callable($factory)) {
			throw new InvalidArgumentException(\sprintf(
				'Got "%s" while expecting callable for: %s',
				\get_debug_type($factory),
				$path
			));
		}

		$options = new RouteOptions($path, $parent);
		$route   = new Route(
			$this,
			$methods_filtered,
			$factory,
			$options,
			$this->source,
			\count($this->sources[$this->source] ?? [])
		);

		$this->sources[$this->source][] = $route;

		$options->autoName($methods_filtered);

		if ($route->isDynamic()) {
			$this->dynamic_routes[] = $route;
		} else {
			$this->static_routes[] = $route;
		}

		$this->ordered = false;

		return $options;
	}

	/**
	 * Register route for CONNECT request method.
	 */
	public function connect(callable|string $path, ?callable $factory = null): RouteOptions
	{
		return $this->map(['connect'], $path, $factory);
	}

	/**
	 * Register route for DELETE request method.
	 */
	public function delete(callable|string $path, ?callable $factory = null): RouteOptions
	{
		return $this->map(['delete'], $path, $factory);
	}

	/**
	 * Register route for GET request method.
	 */
	public function get(callable|string $path, ?callable $factory = null): RouteOptions
	{
		return $this->map(['get'], $path, $factory);
	}

	/**
	 * Register route for HEAD request method.
	 */
	public function head(callable|string $path, ?callable $factory = null): RouteOptions
	{
		return $this->map(['head'], $path, $factory);
	}

	/**
	 * Register route for OPTIONS request method.
	 */
	public function options(callable|string $path, ?callable $factory = null): RouteOptions
	{
		return $this->map(['options'], $path, $factory);
	}

	/**
	 * Register route for PATCH request method.
	 */
	public function patch(callable|string $path, ?callable $factory = null): RouteOptions
	{
		return $this->map(['patch'], $path, $factory);
	}

	/**
	 * Register route for POST request method.
	 */
	public function post(callable|string $path, ?callable $factory = null): RouteOptions
	{
		return $this->map(['post'], $path, $factory);
	}

	/**
	 * Register route for PUT request method.
	 */
	public function put(callable|string $path, ?callable $factory = null): RouteOptions
	{
		return $this->map(['put'], $path, $factory);
	}

	/**
	 * Register route for TRACE request method.
	 */
	public function trace(callable|string $path, ?callable $factory = null): RouteOptions
	{
		return $this->map(['trace'], $path, $factory);
	}

	/**
	 * Applies all refiners registered on each route's {@see RouteOptions}.
	 *
	 * Should be called once per router after all routes are registered —
	 * typically from the {@see RouterCreated} constructor. Routes added by
	 * refiners (e.g. POST siblings) are NOT themselves passed back to refiners.
	 * After this call every processed {@see RouteOptions} will reject new refiners.
	 *
	 * A route provider registered afterwards, from a route table, has its refiners run when it is.
	 */
	public function applyRefiners(): void
	{
		$this->refiners_applied = true;

		// Snapshot before entering the loop so routes added by refiners
		// (e.g. sibling routes) are not themselves refined.
		$this->refine(\array_merge($this->static_routes, $this->dynamic_routes));
	}

	/**
	 * Registers every route provider not registered yet, in order.
	 */
	private function registerAll(): void
	{
		if ($this->all_registered) {
			return;
		}

		$this->all_registered = true;

		foreach (\array_keys($this->providers) as $provider) {
			$this->registerProvider($provider);
		}

		$this->assertUniqueNames();
	}

	/**
	 * Refuses two routes of one name: a lookup by name, a built URI and the route table would reach
	 * one of them only, whichever was mapped first. This catches an explicit name given twice, or
	 * given as another route's auto name, and two routes not named explicitly with the same methods,
	 * host and path, which share an auto name and only one of which a request could ever reach.
	 *
	 * Run where every route is read (the listings, the table's compilation) and when every provider
	 * is registered at once; never per request once a table routes them.
	 */
	private function assertUniqueNames(): void
	{
		$seen = [];

		foreach ([$this->static_routes, $this->dynamic_routes] as $routes) {
			foreach ($routes as $route) {
				$name  = $route->getName();
				$first = $seen[$name] ?? null;

				$unnamed = null !== $first
					&& !$first->getOptions()->isNameExplicit()
					&& !$route->getOptions()->isNameExplicit();

				if ($unnamed) {
					throw new RuntimeException(\sprintf(
						'Two routes not named explicitly have the same methods, host and path, %s:'
						. ' one mapped by %s, the other by %s. Name them apart, or map the route once.',
						self::describeDefinition($route),
						$first->getSource() ?: 'no route provider',
						$route->getSource() ?: 'no route provider'
					));
				}

				if (null !== $first) {
					throw new RuntimeException(\sprintf(
						'The route name "%s" is taken twice: by "%s" (%s) and by "%s" (%s).',
						$name,
						$first->getPath(),
						$first->getSource(),
						$route->getPath(),
						$route->getSource()
					));
				}

				$seen[$name] = $route;
			}
		}
	}

	/**
	 * A route's methods, host and path, as a message names its definition: `GET a.example.com/x`.
	 */
	private static function describeDefinition(Route $route): string
	{
		$methods = $route->getMethods();

		\sort($methods);

		return '"' . \implode(',', $methods) . ' ' . ($route->getHost() ?? '') . $route->getPath() . '"';
	}

	/**
	 * Registers a route provider's routes, in the group the providers map theirs in.
	 */
	private function registerProvider(string $provider): void
	{
		if (isset($this->registered[$provider])) {
			return;
		}

		$this->registered[$provider] = true;

		$group         = $this->current_group;
		$source        = $this->source;
		$global_params = \count($this->global_params);

		$this->current_group = $this->providers_group;
		$this->source        = $provider;

		try {
			/** @var class-string<RouteProviderInterface> $provider */
			$provider::registerRoutes($this);
		} finally {
			$this->current_group = $group;
			$this->source        = $source;
		}

		$routes = $this->sources[$provider] ?? [];

		if (empty($routes) || $global_params !== \count($this->global_params)) {
			$this->eager[$provider] = true;
		}

		if ($this->refiners_applied) {
			// in the order applyRefiners() goes: static routes first
			$this->refine(\array_merge(
				\array_filter($routes, static fn (Route $route): bool => !$route->isDynamic()),
				\array_filter($routes, static fn (Route $route): bool => $route->isDynamic())
			));
		}
	}

	/**
	 * Runs the refiners of the given routes: what a refiner maps belongs to the refined route's source.
	 *
	 * @param Route[] $routes
	 */
	private function refine(array $routes): void
	{
		$source = $this->source;

		try {
			foreach ($routes as $route) {
				$this->source = $route->getSource();

				$route->getOptions()->runRefiners($this, $route);
			}
		} finally {
			$this->source = $source;
		}
	}

	/**
	 * The route a source mapped at a position, its provider registered first: null when there is no
	 * such route.
	 */
	private function routeAt(string $source, int $ordinal): ?Route
	{
		if ('' !== $source) {
			if (!isset($this->providers[$source])) {
				return null;
			}

			$this->registerProvider($source);
		}

		return $this->sources[$source][$ordinal] ?? null;
	}

	/**
	 * Searches the routes for one method, in the route table when there is one: see {@see find()}.
	 */
	private function search(string $method, string $path, bool $all, ?string $host): RouteSearchResult
	{
		if (null !== $this->table) {
			if (!$all) {
				$result = $this->findInTable($this->table, $method, $path, $host);

				if (null !== $result) {
					return $result;
				}
			} else {
				$this->registerAll();
			}
		}

		$found           = null;
		$static          = [];
		$dynamic         = [];
		$static_matches  = [];
		$dynamic_matches = [];

		if (isset($this->allowed_methods[$method])) {
			$this->ensureOrdered();

			foreach ($this->static_routes as $route) {
				$params = [];

				if ($route->is($path, $params, $host)) {
					$item             = ['route' => $route, 'params' => $params];
					$static_matches[] = $item;

					if (self::takes($route, $method)) {
						$static[] = $item;

						if (!$all) {
							break;
						}
					}
				}
			}

			if ($all || empty($static)) {
				foreach ($this->dynamic_routes as $route) {
					$params = [];

					if ($route->is($path, $params, $host)) {
						$item              = ['route' => $route, 'params' => $params];
						$dynamic_matches[] = $item;

						if (self::takes($route, $method)) {
							$dynamic[] = $item;

							if (!$all) {
								break;
							}
						}
					}
				}
			}
		}

		if (isset($static[0])) {
			$status = RouteSearchStatus::FOUND;
			$found  = $static[0];
		} elseif (isset($dynamic[0])) {
			$status = RouteSearchStatus::FOUND;
			$found  = $dynamic[0];
		} elseif (!empty($static_matches) || !empty($dynamic_matches)) {
			$status = RouteSearchStatus::METHOD_NOT_ALLOWED;
		} else {
			$status = RouteSearchStatus::NOT_FOUND;
		}

		return new RouteSearchResult(
			$status,
			$found,
			$static,
			$dynamic,
			$static_matches,
			$dynamic_matches
		);
	}

	/**
	 * Whether a route is one {@see search()} finds for a method: for HEAD, a route that accepts GET too
	 * is left to the search for GET. {@see RouteTable::match()} does the same.
	 */
	private static function takes(Route $route, string $method): bool
	{
		return $route->accept($method) && ('HEAD' !== $method || !$route->accept('GET'));
	}

	/**
	 * Finds, in the route table, the route matching a request: null when the table turns out not to
	 * describe the routes the code maps, and is dropped.
	 */
	private function findInTable(
		RouteTable $table,
		string $method,
		string $path,
		?string $host
	): ?RouteSearchResult {
		if (!isset($this->allowed_methods[$method])) {
			return new RouteSearchResult(RouteSearchStatus::NOT_FOUND, null, [], [], [], []);
		}

		[$status, $at] = $table->match($method, $path, $host);

		if (null === $at) {
			return new RouteSearchResult($status, null, [], [], [], []);
		}

		[$source, $ordinal, $dynamic] = $at;

		$route  = $this->routeAt($source, $ordinal);
		$params = [];

		if (null === $route || !$route->is($path, $params, $host) || !self::takes($route, $method)) {
			$this->dropTable();

			return null;
		}

		$item = ['route' => $route, 'params' => $params];

		return $dynamic
			? new RouteSearchResult($status, $item, [], [$item], [], [$item])
			: new RouteSearchResult($status, $item, [$item], [], [$item], []);
	}

	/**
	 * Stops routing with a table that does not describe the routes the code maps: deletes its file
	 * and registers every provider.
	 */
	private function dropTable(): void
	{
		$table       = $this->table;
		$this->table = null;

		$table?->discard();
		$this->registerAll();
	}

	/**
	 * Ensure routes are ordered by priority.
	 */
	private function ensureOrdered(): void
	{
		if ($this->ordered) {
			return;
		}

		\usort($this->static_routes, $this->routePriorityComparator(...));
		\usort($this->dynamic_routes, $this->routePriorityComparator(...));

		$this->ordered = true;
	}

	/**
	 * Comparator for sorting routes by priority.
	 *
	 * The routes with higher priority values will be sorted before those with lower values. Of two
	 * routes of the same priority, one declaring a host comes first: a catch-all route of every host
	 * would otherwise shadow the same path on one host. Equal routes keep the order they were mapped
	 * in.
	 */
	private function routePriorityComparator(Route $a, Route $b): int
	{
		$ap = $a->getOptions()->getPriority(true);
		$bp = $b->getOptions()->getPriority(true);

		if ($ap === $bp) {
			return self::hostRank($a) <=> self::hostRank($b);
		}

		return ($ap > $bp) ? -1 : 1;
	}

	/**
	 * Where a route stands among routes of one priority: a literal host first, as a static path
	 * comes before a dynamic one, then a host with a part, then a route of every host.
	 */
	private static function hostRank(Route $route): int
	{
		$host = $route->getHost();

		if (null === $host) {
			return 2;
		}

		// A host takes no port, so `:` here is a part, as `{` and an optional `[` are.
		return false === \strpbrk($host, '{[:') ? 0 : 1;
	}

	/**
	 * Run the route that match the current request path.
	 *
	 * @param RouteInfo $ri The route info to run
	 *
	 * @throws Throwable
	 */
	private function runRoute(RouteInfo $ri): void
	{
		$route   = $ri->route();
		$handler = $ri->getEffectiveHandler();

		$context = $ri->getContext();

		// The trail of this request tree, on its root context, for what a refusal reports.
		$history = $context->navigator()->recordRouteRun($route->getName(), $route->getPath());

		// A sub-request inside a sub-request is how a route that redirects to itself recurses: what is
		// bounded is how deep the chain goes, never how many routes the tree ran. Counting the routes
		// refused the tenth sub-request of a page making ten of them one after the other, which is no
		// recursion at all; and the same route deeper down is not a cycle either, since its params
		// may be a smaller part of the work (a tree rendered node by node). The root itself is never
		// refused, so a request with no parent reads no setting here.
		$depth = $context->subRequestDepth();

		if ($depth > 0 && $depth > (int) Settings::get('oz.request', 'OZ_SUB_REQUEST_MAX_DEPTH')) {
			throw new RuntimeException('Possible recursive redirection.', [
				'depth'  => $depth,
				'routes' => $history,
			]);
		}

		$debug_data = static fn (Route $route, array $data = []): array => [
			'route' => $route->getPath(),
		] + $data;

		$ob_level = \ob_get_level();

		try {
			\ob_start();
			$return        = \call_user_func($handler, $ri);
			$output_buffer = \ob_get_clean();
		} catch (Throwable $t) {
			// Close what was opened here, rather than only emptying it: `ob_clean()` leaves the
			// buffer open, and the only thing that used to close it was the error path
			// (`BaseException::informClient()` unwinds to level 1). A handler that responds and then
			// throws -- what `respond(): never` promises and application code is written around --
			// never reaches that path, so in a worker every such request leaked one level, for the
			// life of the process, with the response nesting deeper inside orphaned buffers.
			while (\ob_get_level() > $ob_level && \ob_end_clean()) {
				// Stops on a buffer that refuses to be removed rather than spinning on it.
			}

			// throw again exactly the same
			throw $t;
		}

		if (!empty($output_buffer)) {
			throw new RuntimeException(
				'Writing to output buffer is not allowed.',
				$debug_data($route, ['output_buffer' => $output_buffer])
			)->suspectCallable($handler);
		}

		if (!$return instanceof Response) {
			throw new RuntimeException(\sprintf(
				'Invalid return type, got "%s" will expecting "%s".',
				\get_debug_type($return),
				Response::class
			), $debug_data($route))->suspectCallable($handler);
		}

		$ri->getContext()
			->setResponse($return);

		$ri->finalize($return);
	}
}
