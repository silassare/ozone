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

namespace OZONE\Core\App;

use OZONE\Core\Auth\AuthUsers;
use OZONE\Core\Auth\Interfaces\AuthenticationMethodInterface;
use OZONE\Core\Auth\Interfaces\AuthenticationMethodStatefulInterface;
use OZONE\Core\Auth\Methods\RunAuth;
use OZONE\Core\Auth\StatefulAuthenticationMethodStore;
use OZONE\Core\Exceptions\BadRequestException;
use OZONE\Core\Exceptions\BaseException;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\NotFoundException;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Forms\FormDataClean;
use OZONE\Core\Hooks\Events\FinishHook;
use OZONE\Core\Hooks\Events\RequestHook;
use OZONE\Core\Hooks\Events\ResponseHook;
use OZONE\Core\Http\ClientInfo;
use OZONE\Core\Http\Headers;
use OZONE\Core\Http\HTTPEnvironment;
use OZONE\Core\Http\Request;
use OZONE\Core\Lang\Polyglot;
use OZONE\Core\Http\Response;
use OZONE\Core\Http\ResponseEmitter;
use OZONE\Core\Http\Uri;
use OZONE\Core\Maintenance\MaintenanceException;
use OZONE\Core\Maintenance\MaintenanceGate;
use OZONE\Core\OZone;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;
use OZONE\Core\Runtime\Exceptions\RequestFinished;
use OZONE\Core\Runtime\Interfaces\ResponseSinkInterface;
use OZONE\Core\Runtime\Runtime;
use OZONE\Core\Scopes\ScopeKind;
use PHPUtils\Store\StoreNotEditable;
use Throwable;

/**
 * Class Context.
 *
 * One request (or sub-request) and everything about it: the request and response, the
 * matched route, the context tree (root, current, parent) and the router. Its other
 * concerns live in dedicated objects, which the shortcut methods below delegate to:
 *
 * - {@see self::client()}: client IP, host, origin ({@see ClientInfo});
 * - {@see self::authState()}: the authentication method, stateful store and users
 *   ({@see ContextAuth});
 * - sub-requests and redirections ({@see Navigator});
 * - sending the response ({@see ResponseEmitter}, or the worker's {@see ResponseSinkInterface}).
 *
 * @psalm-import-type AnonymousCallKey from Navigator
 */
final class Context
{
	public const int CONTEXT_TYPE_API = 1;

	public const int CONTEXT_TYPE_WEB = 2;

	/**
	 * A path a scope may be served at ({@see self::scopePath()}): plain segments, each led by a slash,
	 * or nothing for the origin's root.
	 */
	public const string SCOPE_PATH_PATTERN = '#^(?:/[A-Za-z0-9._~-]+)*$#';

	private bool $handle_called = false;

	private bool $is_sub_request;

	private int $context_type;

	private ?Router $t_router = null;

	private HTTPEnvironment $http_environment;

	private Request $request;

	private Response $response;

	private ContextAuth $auth_state;

	private ?ClientInfo $client = null;

	private ?Navigator $navigator = null;

	private ?RouteInfo $route_info = null;

	/**
	 * The language this request answers in: {@see self::getLanguage()}.
	 */
	private ?string $language = null;

	/**
	 * The maintenance holding this request until its route's authentication shows a signed-in
	 * administrator, or null for a request no maintenance holds ({@see MaintenanceGate}).
	 */
	private ?MaintenanceGate $maintenance = null;

	/**
	 * The output buffer level when this request began: {@see self::outputBufferLevel()}.
	 */
	private readonly int $output_buffer_level;

	/**
	 * What this request is, when it is a route called as nobody: the call, and the context that
	 * made it ({@see self::anonymousCall()}).
	 *
	 * @var null|array{key: AnonymousCallKey, caller: Context}
	 */
	private ?array $anonymous_call = null;

	private static ?self $root_context    = null;
	private static ?self $current_context = null;

	/**
	 * Context constructor.
	 *
	 * @param null|ResponseSinkInterface $response_sink where the response goes instead of PHP's
	 *                                                  output; a root context's only, see
	 *                                                  {@see self::getResponseSink()}
	 */
	public function __construct(
		HTTPEnvironment $http_env,
		?Request $request = null,
		private readonly ?self $parent = null,
		bool $is_api = true,
		private readonly ?ResponseSinkInterface $response_sink = null
	) {
		if (null === self::$root_context) {
			self::$root_context = $this;
		} elseif (null === $parent) {
			throw new RuntimeException('Parent context is required. Root context already set.');
		}

		$this->is_sub_request      = null !== $this->parent;
		$this->context_type        = $is_api ? self::CONTEXT_TYPE_API : self::CONTEXT_TYPE_WEB;
		$this->output_buffer_level = \ob_get_level();

		$this->http_environment = $http_env;
		$this->request          = $request ?? Request::createFromHTTPEnvironment($http_env);
		$headers                = new Headers(['Content-Type' => 'text/html; charset=UTF-8']);
		$response               = new Response(200, $headers);
		$this->response         = $response->withProtocolVersion($this->request->getProtocolVersion());

		$this->auth_state = new ContextAuth(new AuthUsers($this));
	}

	/**
	 * Disable clone.
	 */
	private function __clone() {}

	/**
	 * Ends the current request's context tree, so the next request can start its own.
	 *
	 * A root context is refused while one is already set, and the request lifecycle normally ends in
	 * `exit`, so one process serves one request. A persistent worker (RoadRunner, Swoole,
	 * FrankenPHP worker mode) has to call this between requests instead -- together with
	 * {@see OZone::endRequest()}, which releases the rest of the per-request state.
	 *
	 * @internal
	 */
	public static function release(): void
	{
		self::$root_context    = null;
		self::$current_context = null;
	}

	/**
	 * Takes the context tree out of use, so that a request made in process can own a root of its own,
	 * until {@see self::restoreTree()} is given what this returns.
	 *
	 * @internal for {@see Navigator::callAnonymously()}
	 *
	 * @return array{0: null|self, 1: null|self} the root and current contexts
	 */
	public static function detachTree(): array
	{
		$tree = [self::$root_context, self::$current_context];

		self::$root_context    = null;
		self::$current_context = null;

		return $tree;
	}

	/**
	 * Puts back the context tree {@see self::detachTree()} took out of use.
	 *
	 * @internal for {@see Navigator::callAnonymously()}
	 *
	 * @param array{0: null|self, 1: null|self} $tree what {@see self::detachTree()} returned
	 */
	public static function restoreTree(array $tree): void
	{
		[self::$root_context, self::$current_context] = $tree;
	}

	/**
	 * Returns the current context.
	 */
	public static function current(): static
	{
		if (!isset(self::$current_context)) {
			if (!isset(self::$root_context)) {
				throw new RuntimeException('No context was created.');
			}

			return self::$root_context;
		}

		return self::$current_context;
	}

	/**
	 * Whether a request's context tree exists (between two requests of a worker, it does not).
	 */
	public static function hasRoot(): bool
	{
		return null !== self::$root_context;
	}

	/**
	 * Gets the root context.
	 */
	public static function root(): static
	{
		if (!isset(self::$root_context)) {
			throw new RuntimeException('No context was created.');
		}

		return self::$root_context;
	}

	/**
	 * A context for building the addresses of the scope in use, on that scope's own address: a GET
	 * of `/` at its `OZ_DEFAULT_ORIGIN`, served as its kind serves (its routers), with no header of
	 * the request being served.
	 *
	 * What a link is built with when the request it is built in is not where it leads: a message's,
	 * drawn in an API request for a reader of the site, or by a worker whose request is the console's
	 * mock (`http://localhost`). A child of the root, never in use: it answers nothing, it addresses.
	 *
	 * @throws RuntimeException when no context was created
	 */
	public static function atScopeOrigin(): self
	{
		$path   = self::scopePath();
		$origin = Uri::createFromString((string) Settings::get('oz.request', 'OZ_DEFAULT_ORIGIN'))
			->withPath($path . '/');
		// The scope's entry point at its path, as a web server mounting it there reports it: what a
		// request's base path is read off ({@see Uri::createFromEnvironment()}).
		$env    = HTTPEnvironment::fromParts('GET', (string) $origin, [], [
			'REMOTE_ADDR' => '127.0.0.1',
			'SCRIPT_NAME' => $path . '/index.php',
		]);

		return new self(
			$env,
			null,
			self::root(),
			ScopeKind::API === ScopeKind::of(scope())
		);
	}

	/**
	 * The path the scope in use is served at on its origin (`oz.request.OZ_SCOPE_PATH`), as `''` for
	 * the root or `/segment/...` with no trailing slash.
	 *
	 * @throws RuntimeException when the setting is not a path of plain segments
	 */
	public static function scopePath(): string
	{
		$path = \trim((string) Settings::get('oz.request', 'OZ_SCOPE_PATH', ''), '/');

		if ('' === $path) {
			return '';
		}

		if (!\preg_match(self::SCOPE_PATH_PATTERN, '/' . $path)) {
			throw new RuntimeException(\sprintf(
				'oz.request.OZ_SCOPE_PATH is "%s", not a path of plain segments such as "/api".',
				$path
			));
		}

		return '/' . $path;
	}

	/**
	 * Checks whether json response should be returned.
	 */
	public function shouldReturnJSON(): bool
	{
		$accept = $this->request->getHeaderLine('HTTP_ACCEPT');

		// in api context, we always return json
		// if the request accept contains application/json
		if ($this->isApiContext()) {
			return \is_int(\strpos($accept, 'application/json'));
		}

		// in web context, we return json
		// if the request accept does not contains text/html
		// and contains application/json
		return !\is_int(\strpos($accept, 'text/html')) && \is_int(\strpos($accept, 'application/json'));
	}

	/**
	 * Handle the incoming request.
	 *
	 * @return $this
	 */
	public function handle(): static
	{
		if ($this->handle_called) {
			throw new RuntimeException('The request is already handled.');
		}

		$this->handle_called = true;

		$previous              = self::$current_context;
		self::$current_context = $this;

		try {
			$uri           = $this->request->getUri();
			$internal_path = OZone::isInternalPath($uri->getPath());

			// prevent request to any internal route path
			// this is allowed only in sub-request
			if ($internal_path && !$this->is_sub_request) {
				throw new ForbiddenException();
			}

			// Before anything a project hooks on a request: a request a maintenance holds runs nothing
			// it does not have to. A sub-request belongs to a request that was let through.
			if (!$this->is_sub_request) {
				$this->maintenance = MaintenanceGate::hold($this);
			}

			new RequestHook($this)->dispatch();

			$this->getRouter()
				->handle($this, function (RouteInfo $route_info): void {
					$this->authenticate($route_info);
				});
		} catch (RequestFinished $finished) {
			// Control flow, not an error: a persistent runtime uses it where PHP-FPM would `exit`,
			// so it has to reach the worker loop rather than become a response.
			throw $finished;
		} catch (Throwable $t) {
			// A held request is answered as maintenance whatever stopped it on the way: a route it did
			// not find, an authentication it could not give, a database being migrated under it.
			if (null !== $this->maintenance && !$t instanceof MaintenanceException) {
				$t = $this->maintenance->refusal();
			}

			BaseException::tryConvert($t)
				->informClient($this);
		} finally {
			self::$current_context = $previous;
		}

		return $this;
	}

	/**
	 * The maintenance holding this request, or null when none does.
	 *
	 * @internal for the router, which answers a held request that matches no route without
	 *           dispatching anything a project listens to
	 */
	public function maintenanceHold(): ?MaintenanceGate
	{
		return $this->maintenance;
	}

	/**
	 * The output buffer level when this request began: what is above it is the request's own output,
	 * which an error answer drops, and what is at or below it belongs to whoever started the request
	 * -- a server's buffer, or the handler that made this sub-request.
	 *
	 * @internal
	 */
	public function outputBufferLevel(): int
	{
		return $this->output_buffer_level;
	}

	/**
	 * Gets HTTP environment.
	 */
	public function getHTTPEnvironment(): StoreNotEditable
	{
		return new StoreNotEditable($this->http_environment->all());
	}

	/**
	 * Gets request instance object.
	 */
	public function getRequest(): Request
	{
		return $this->request;
	}

	/**
	 * Gets route info instance object.
	 */
	public function getRouteInfo(): RouteInfo
	{
		if (!isset($this->route_info)) {
			throw new RuntimeException('No route info yet: the router has not matched a route.');
		}

		return $this->route_info;
	}

	/**
	 * Gets response.
	 */
	public function getResponse(): Response
	{
		return $this->response;
	}

	/**
	 * Sets response.
	 */
	public function setResponse(Response $response): static
	{
		$this->response = $response;

		return $this;
	}

	/**
	 * Gets the parent context of a sub-request, or null for a request.
	 */
	public function getParent(): ?self
	{
		return $this->parent;
	}

	/**
	 * Marks this request as a route called as nobody, by the context given.
	 *
	 * @internal for {@see Navigator::callAnonymously()}
	 *
	 * @param AnonymousCallKey $key
	 *
	 * @throws RuntimeException when this is a sub-request or was handled already
	 */
	public function asAnonymousCallOf(self $caller, array $key): static
	{
		if (null !== $this->parent || $this->handle_called) {
			throw new RuntimeException('Only a request not handled yet can be an anonymous call.');
		}

		$this->anonymous_call = ['key' => $key, 'caller' => $caller];

		return $this;
	}

	/**
	 * The call this request answers when it is a route called as nobody, and the context that made
	 * it; null for any other request.
	 *
	 * Each call keeps its own, so the calls in flight are found from any of them by walking back
	 * through the callers, and nothing about them is kept anywhere else.
	 *
	 * @return null|array{key: AnonymousCallKey, caller: Context}
	 */
	public function anonymousCall(): ?array
	{
		return $this->anonymous_call;
	}

	/**
	 * How many requests this one is a sub-request of: 0 for a request, 1 for its sub-requests.
	 */
	public function subRequestDepth(): int
	{
		$depth   = 0;
		$context = $this->parent;

		while (null !== $context) {
			++$depth;
			$context = $context->parent;
		}

		return $depth;
	}

	/**
	 * The language this request answers in, as the request itself gave it -- a `{lang}` route
	 * parameter above all -- or null when nothing in the request said.
	 *
	 * Request scoped, and deliberately: a language in the URL path says which language to answer in
	 * completely, on every request, with no memory needed. Storing it instead would keep a session
	 * for a visitor who has done nothing, which sends two cookies, writes a row, and leaves a
	 * response no shared cache may hold ({@see Polyglot::getLanguage()}). A sub-request inherits it
	 * until its own route sets one.
	 */
	public function getLanguage(): ?string
	{
		return $this->language ?? $this->parent?->getLanguage();
	}

	/**
	 * Sets the language this request answers in, for this request only.
	 *
	 * Through {@see Polyglot::useLanguage()}, which is what validates it against the enabled
	 * languages. A language the visitor *chose* and that must outlive the request is
	 * {@see Polyglot::setUserLanguage()}.
	 *
	 * @internal
	 */
	public function setLanguage(string $language): static
	{
		$this->language = $language;

		return $this;
	}

	/**
	 * What the request tells about its client: IP, host, origin.
	 */
	public function client(): ClientInfo
	{
		return $this->client ??= new ClientInfo($this->http_environment, $this->request);
	}

	/**
	 * The authentication state of the request.
	 */
	public function authState(): ContextAuth
	{
		return $this->auth_state;
	}

	/**
	 * The navigator handling sub-requests and redirections.
	 *
	 * @internal use {@see self::callRoute()}, {@see self::redirect()}, ...
	 */
	public function navigator(): Navigator
	{
		return $this->navigator ??= new Navigator($this, $this->http_environment);
	}

	/**
	 * Runs a callable as a run ({@see RunAuth}): what reads who is authenticated reads the run,
	 * and what was in force before is put back when it returns or throws.
	 *
	 * @template T
	 *
	 * @param callable():T $fn
	 *
	 * @return T
	 */
	public function runAs(RunAuth $run, callable $fn): mixed
	{
		$this->auth_state->runAs($run);

		try {
			return $fn();
		} finally {
			$this->auth_state->endRun();
		}
	}

	/**
	 * Gets current auth.
	 *
	 * Shortcut for {@see ContextAuth::method()}.
	 */
	public function auth(): AuthenticationMethodInterface
	{
		return $this->auth_state->method();
	}

	/**
	 * Checks if we have an authenticated user.
	 *
	 * @return bool true when user is authenticated, false otherwise
	 */
	public function hasAuthenticatedUser(): bool
	{
		return $this->auth_state->hasAuthenticatedUser();
	}

	/**
	 * Checks if we have a stateful auth method.
	 */
	public function hasStatefulAuth(): bool
	{
		return $this->auth_state->isStateful();
	}

	/**
	 * Gets {@link AuthenticationMethodStatefulInterface} instance object.
	 */
	public function requireStatefulAuth(): AuthenticationMethodStatefulInterface
	{
		return $this->auth_state->requireStateful();
	}

	/**
	 * Try to get the state if the auth method is stateful.
	 */
	public function authStore(): ?StatefulAuthenticationMethodStore
	{
		return $this->auth_state->store();
	}

	/**
	 * Make sure we have a stateful auth method and return its store.
	 */
	public function requireAuthStore(): StatefulAuthenticationMethodStore
	{
		return $this->auth_state->requireStore();
	}

	/**
	 * Gets attached {@link AuthUsers} instance object.
	 */
	public function getAuthUsers(): AuthUsers
	{
		return $this->auth_state->users();
	}

	/**
	 * Gets the router instance object.
	 */
	public function getRouter(): Router
	{
		if (!isset($this->t_router)) {
			$this->t_router = $this->isApiContext() ? OZone::getApiRouter() : OZone::getWebRouter();
		}

		return $this->t_router;
	}

	/**
	 * Checks if we are in WebSite context.
	 */
	public function isWebContext(): bool
	{
		return self::CONTEXT_TYPE_WEB === $this->context_type;
	}

	/**
	 * Checks if we are in API context.
	 */
	public function isApiContext(): bool
	{
		return self::CONTEXT_TYPE_API === $this->context_type;
	}

	/**
	 * Checks it is a sub-request.
	 */
	public function isSubRequest(): bool
	{
		return $this->is_sub_request;
	}

	/**
	 * Gets base url.
	 */
	public function getBaseUrl(): string
	{
		return $this->buildUri('/')
			->getBaseUrl();
	}

	/**
	 * Builds URI with a given path and query data.
	 */
	public function buildUri(string $path, array $query = []): Uri
	{
		return $this->request->getUri()
			->withHost($this->client()->host())
			->withPath($path, true)
			->withQueryArray($query);
	}

	/**
	 * Builds the URI of a named route with given parameters and query data.
	 *
	 * On the host being served, unless the route declares another one: the URI then names that host,
	 * with the scheme and port of the request ({@see Router::buildRouteHost()}).
	 */
	public function buildRouteUri(string $name, array $params = [], array $query = []): Uri
	{
		$router = $this->getRouter();
		$uri    = $this->buildUri($router->buildRoutePath($this, $name, $params), $query);
		$host   = $router->buildRouteHost($this, $name, $params);

		return null === $host ? $uri : $uri->withHost($host);
	}

	/**
	 * Gets the client IP address.
	 *
	 * Shortcut for {@see ClientInfo::ip()}.
	 *
	 * @param bool $with_port append the client port; only known when the client is the TCP peer
	 */
	public function getUserIP(bool $with_port = false): ?string
	{
		return $this->client()->ip($with_port);
	}

	/**
	 * Whether the TCP peer is a trusted proxy (see `oz.proxies`).
	 */
	public function isFromTrustedProxy(): bool
	{
		return $this->client()->isFromTrustedProxy();
	}

	/**
	 * Gets the host.
	 *
	 * Shortcut for {@see ClientInfo::host()}.
	 */
	public function getHost(bool $with_port = false): string
	{
		return $this->client()->host($with_port);
	}

	/**
	 * Gets default origin.
	 */
	public function getDefaultOrigin(): string
	{
		return $this->client()->defaultOrigin();
	}

	/**
	 * Sends response to the client.
	 *
	 * Should be called only once.
	 * As it will finish/terminate the request.
	 */
	public function respond(?Response $with = null): never
	{
		if (null !== $with) {
			$this->response = $with;
		}

		new ResponseHook($this)->dispatch();

		// A route called as nobody keeps nothing: there is no visitor to come back for it.
		if (null === $this->anonymous_call && $this->auth_state->isStateful()) {
			$this->auth_state->requireStateful()->persist();
		}

		$this->response = ResponseEmitter::prepare($this->response, $this->request);

		$sink = $this->getResponseSink();

		if (null === $sink) {
			ResponseEmitter::emit($this->response);
		} else {
			$sink->send($this->response);
		}

		$this->finish($sink);
	}

	/**
	 * Where the response of this request goes, or null when it is written to PHP's output
	 * (`header()` and `echo`).
	 *
	 * The sink belongs to the request, so a sub-request answers through its root's: it is the
	 * worker loop's, given to {@see OZone::handleRequest()} with the request it came with.
	 */
	public function getResponseSink(): ?ResponseSinkInterface
	{
		return null === $this->parent ? $this->response_sink : $this->parent->getResponseSink();
	}

	/**
	 * Makes sub-request with a given route name.
	 *
	 * @param string $route_name        route name to be called
	 * @param array  $params            route parameters
	 * @param array  $query             query parameters
	 * @param bool   $override_response if true, the response will be set to the current context
	 */
	public function callRoute(
		string $route_name,
		array $params = [],
		array $query = [],
		bool $override_response = true
	): Response {
		return $this->navigator()->callRoute($route_name, $params, $query, $override_response);
	}

	/**
	 * A sub-request to a named route, made and not handled.
	 *
	 * Shortcut for {@see Navigator::subRequestTo()}.
	 *
	 * @param array<string, mixed>  $body    the form's values, as a parsed body
	 * @param array<string, string> $headers the headers set on it
	 */
	public function subRequestTo(
		string $route_name,
		array $params,
		string $method,
		array $body = [],
		array $headers = []
	): self {
		return $this->navigator()->subRequestTo($route_name, $params, $method, $body, $headers);
	}

	/**
	 * Checks the form of the route this request goes to, and runs nothing else of it: the route is
	 * matched, its caller authenticated and its guards run, as handling it would, and its form
	 * validated -- a completed resumable filling where the request carries its ref -- but its handler
	 * is never called and no route event is dispatched. A resumable filling it reads is left in
	 * place, for the route to consume when it is handled.
	 *
	 * For one who keeps a route's form values without sending them to it; a request is checked or
	 * handled, once.
	 *
	 * @throws NotFoundException     when no route takes this request
	 * @throws InvalidFormException  when the values do not fit the route's form
	 * @throws ForbiddenException    when the route's guards refuse the caller
	 * @throws BadRequestException   when the route is answered by an interceptor, which has no form
	 */
	public function checkForm(): FormDataClean
	{
		if ($this->handle_called) {
			throw new RuntimeException('The request is already handled.');
		}

		$this->handle_called = true;

		$previous              = self::$current_context;
		self::$current_context = $this;

		try {
			return $this->getRouter()
				->checkForm($this, function (RouteInfo $route_info): void {
					$this->authenticate($route_info);
				});
		} finally {
			self::$current_context = $previous;
		}
	}

	/**
	 * Calls a route as an anonymous visitor would, in this process: a request of its own, with no
	 * session, no identity, no body and nothing of this request's, in the route's scope.
	 *
	 * Shortcut for {@see Navigator::callAnonymously()}.
	 *
	 * @param string      $route_name the route name: a GET, by name only
	 * @param array       $params     the route parameters
	 * @param array       $query      the query parameters
	 * @param null|string $scope      the scope of the route, null for the one in use
	 * @param null|string $language   the language asked for (`Accept-Language`), null for none
	 *
	 * @return Response what a visitor would be answered, unsent
	 */
	public function callAnonymously(
		string $route_name,
		array $params = [],
		array $query = [],
		?string $scope = null,
		?string $language = null
	): Response {
		return $this->navigator()->callAnonymously($route_name, $params, $query, $scope, $language);
	}

	/**
	 * Makes sub-request with a given path.
	 *
	 * @param string $path              path to be called
	 * @param array  $attributes        attributes to be passed to the request
	 * @param array  $query             query parameters to be passed to the request
	 * @param bool   $override_response if true, the response will be set to the current context
	 */
	public function callPath(
		string $path,
		array $attributes = [],
		array $query = [],
		bool $override_response = true
	): Response {
		return $this->navigator()->callPath($path, $attributes, $query, $override_response);
	}

	/**
	 * Redirect the client to a given url.
	 *
	 * @param string|Uri $to     the redirect destination url
	 * @param null|int   $status the redirect HTTP status code
	 */
	public function redirect(string|Uri $to, ?int $status = null): never
	{
		$this->navigator()->redirect($to, $status);
	}

	/**
	 * Redirect to route.
	 *
	 * @param string   $route_name  the route name
	 * @param array    $params      the route parameters
	 * @param array    $query       the query parameters
	 * @param bool     $inform_user whether to inform the user about the redirection
	 * @param null|int $status      the redirect HTTP status code
	 */
	public function redirectRoute(
		string $route_name,
		array $params = [],
		array $query = [],
		bool $inform_user = true,
		?int $status = null,
	): never {
		$this->navigator()->redirectRoute($route_name, $params, $query, $inform_user, $status);
	}

	/**
	 * Gets the request `Origin` header, when it is an http(s) origin.
	 *
	 * Shortcut for {@see ClientInfo::origin()}.
	 */
	public function getRequestOrigin(): ?string
	{
		return $this->client()->origin();
	}

	/**
	 * Gets the request origin or referer.
	 *
	 * Shortcut for {@see ClientInfo::originOrReferer()}; never trust it for security decisions.
	 */
	public function getRequestOriginOrReferer(): ?string
	{
		return $this->client()->originOrReferer();
	}

	/**
	 * Returns custom headers name for use in CORS.
	 *
	 * Shortcut for {@see ClientInfo::corsAllowedHeaders()}.
	 */
	public function getAllowedHeadersNameList(): array
	{
		return $this->client()->corsAllowedHeaders();
	}

	/**
	 * Finish the request.
	 *
	 * @param null|ResponseSinkInterface $sink the sink that took the response, if any
	 */
	private function finish(?ResponseSinkInterface $sink): never
	{
		// A route called as nobody was answered to the code that called it, which goes on: nothing is
		// flushed, the request that made the call has its own `FinishHook` to come, and its process
		// does not end here whatever the runtime.
		if (null !== $this->anonymous_call) {
			throw new RequestFinished();
		}

		$runtime = Runtime::current();

		// The response is on its way; what follows runs with the client already served. A sink has
		// sent it already, and flushing PHP's output would write to whatever the server made of
		// STDOUT -- under RoadRunner, the protocol pipe.
		if (null === $sink) {
			$runtime->flushRequest();
		}

		new FinishHook($this)->dispatch();

		// How a request ends is the runtime's business, and the only thing a persistent process does
		// differently: PHP-FPM exits here, a worker unwinds to its loop. Either way nothing written
		// after a call to this runs. That is the published contract of `respond()` being `: never`,
		// which application code writes against as much as the framework does -- a handler that
		// responds and then falls through to a throw, a redirect, or a `return` it expects to be
		// unreachable. A runtime that merely skipped the exit would run all of it.
		$runtime->terminate();
	}

	/**
	 * Authenticates the request with the matched route's methods, see
	 * {@see ContextAuth::authenticate()}, then lets a request a maintenance holds through only when
	 * that shows a signed-in administrator ({@see MaintenanceGate::admits()}).
	 *
	 * @throws ForbiddenException
	 * @throws MaintenanceException
	 */
	private function authenticate(RouteInfo $ri): void
	{
		$this->route_info = $ri;

		$hold = $this->maintenance;

		if (null !== $hold && $hold->exempts($ri)) {
			$this->maintenance = $hold = null;
		}

		$this->auth_state->authenticate($ri, $this->parent?->auth_state);

		if (null === $hold) {
			return;
		}

		// Before the guards and the handler: a held request runs nothing of the route but what says
		// who is asking.
		$hold->screenAuthenticated($this);

		$this->maintenance = null;
	}
}
