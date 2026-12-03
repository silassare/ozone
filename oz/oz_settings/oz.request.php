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

use OZONE\Core\App\Settings;
use OZONE\Core\Web\DefaultRobotsTxtProvider;
use OZONE\Core\Web\Interfaces\RobotsTxtProviderInterface;

return [
	/**
	 * How each key of this group takes what a later source says (`Settings::MERGE_KEY`).
	 */
	Settings::MERGE_KEY => [
		// Every source adds the headers its own routes need, rather than restating the others'.
		'OZ_CORS_ALLOWED_HEADERS' => Settings::MERGE_APPEND,
	],

	/**
	 * Allowed CORS headers.
	 *
	 * Appended across sources: a plugin adds what it needs without dropping what another declared. A
	 * project that must take one away restates the whole list with the `replace` strategy, or locks it.
	 */
	'OZ_CORS_ALLOWED_HEADERS'     => ['accept', 'content-type'],

	/**
	 * Origins allowed to read responses cross-origin (with cookies).
	 *
	 * - 'self': the app origin (`OZ_DEFAULT_ORIGIN`);
	 * - 'https://app.example.com': one origin;
	 * - ['self', 'https://app.example.com', 'http://localhost:3000']: a list;
	 * - '*': any origin, but WITHOUT credentials (no cookies), for public APIs.
	 *
	 * Origins are compared on scheme, host and port. The request's own origin is
	 * always allowed. A request from a disallowed origin is rejected with
	 * `OZ_CROSS_SITE_REQUEST_NOT_ALLOWED`.
	 *
	 * @default 'self'
	 */
	'OZ_CORS_ALLOWED_ORIGIN'      => 'self',

	/**
	 * Access-Control-Max-Age header value.
	 *
	 * @default 86400 (24 hours)
	 */
	'OZ_CORS_ALLOWED_MAX_AGE'      => 86400,

	/**
	 * Security headers added to every response, unless the handler already set them.
	 *
	 * Set a header to null to not send it. `Strict-Transport-Security` is only sent over https.
	 * Override per scope (`scopes/{name}/settings/oz.request.php`).
	 */
	'OZ_SECURITY_HEADERS'          => [
		'X-Frame-Options'           => 'SAMEORIGIN',
		'X-Content-Type-Options'    => 'nosniff',
		'Referrer-Policy'           => 'strict-origin-when-cross-origin',
		// e.g. 'max-age=31536000; includeSubDomains'
		'Strict-Transport-Security' => null,
		// Written out here, this is the header as written: a policy stated as a string is the
		// project's to keep whole, so the directives of `OZ_CONTENT_SECURITY_POLICY` are not
		// composed into it. Left null, the directives below are what is sent.
		'Content-Security-Policy'   => null,
	],

	/**
	 * What a response tells the browser it may load, as the directives it is made of.
	 *
	 * Sent as `Content-Security-Policy` by `MainBootHookReceiver::onResponse()`, unless the
	 * handler set that header itself or `OZ_SECURITY_HEADERS` carries it written out. `[]` sends
	 * no header at all, which is what an API serving no HTML wants.
	 *
	 * Declared as a map rather than as the string it becomes so that it layers: a settings map
	 * merges key by key, so a plugin, a scope or a project tightens `img-src` alone and keeps
	 * every other directive the sources before it declared. A source adding to the lists instead
	 * of replacing them declares `'OZ_CONTENT_SECURITY_POLICY' => Settings::MERGE_APPEND` under
	 * `Settings::MERGE_KEY`, and one that must stay as written locks it.
	 *
	 * A directive that is not written is answered by the one it falls back to
	 * (`ContentSecurityPolicy::FALLBACK`), so a policy says more than it writes.
	 *
	 * **Empty, so nothing is sent until a project says so.** Which origins a page may load is a
	 * fact about a project, not about a framework: a policy sent by default would be wrong for
	 * every project that loads a font, a map, a payment widget or an analytics script, and a
	 * default that breaks a working page is one a project switches off rather than tightens. A
	 * project ready to send one starts from `ContentSecurityPolicy::STRICT`:
	 *
	 * ```php
	 * 'OZ_CONTENT_SECURITY_POLICY' => ContentSecurityPolicy::STRICT,
	 * ```
	 *
	 * and widens a directive for what it really loads. What a page needs beyond the project's
	 * policy is granted by the handler that renders it, never here.
	 *
	 * @default [] (no header)
	 */
	'OZ_CONTENT_SECURITY_POLICY'   => [],

	/**
	 * Default origin to use when the request does not have an origin header.
	 *
	 * @default 'http://localhost'
	 */
	'OZ_DEFAULT_ORIGIN'            => 'http://localhost',

	/**
	 * The path this scope is served at on its origin: `''` for the origin's root, `/api` for a scope
	 * a web server serves at `https://example.com/api/` -- a scope's `public/<scope>/` under a
	 * document root that is `public/`, or a location handing it its entry point.
	 *
	 * A request served there knows it already: its base path is read off `SCRIPT_NAME`. This is for
	 * what is built with no such request: a link drawn in a message, by a worker, or by another
	 * scope ({@see \OZONE\Core\App\Context::atScopeOrigin()}), and the server configuration
	 * `oz deploy init` generates, which mounts each scope at its path.
	 *
	 * @default ''
	 */
	'OZ_SCOPE_PATH'                => '',

	/**
	 * The scope that answers a link to a route only the API serves (a signed QR code's image) when
	 * it is built outside the API, by name: in a web scope's page or in a message drawn there. Null
	 * takes the project's one scope of kind `api`, and is an error where it has several.
	 *
	 * @default null
	 */
	'OZ_API_SCOPE'                 => null,

	/**
	 * Hosts, besides the current one, that a redirection may send a client to.
	 *
	 * Every redirection is checked against this list (`Navigator::redirect()`), so a destination a
	 * route took from the request (the `next` parameter of `/logout`, a `?return=` of a project's
	 * own) cannot be used as an open redirect. The current request's host is always allowed.
	 *
	 * - []: this host only;
	 * - ['example.com', 'https://app.example.com']: those hosts too, a URL reduced to its host;
	 * - ['*']: any host. This is an open redirect: only set it where sending a client anywhere it
	 *   asks for is the point.
	 *
	 * Hosts are compared on the host alone, lowercased: a port and a path take no part. A
	 * destination this list does not allow fails with `OZ_REDIRECT_HOST_NOT_ALLOWED`.
	 *
	 * @default []
	 */
	'OZ_REDIRECT_ALLOWED_HOSTS'    => [],

	/**
	 * How deep a chain of sub-requests may go: a sub-request made by a sub-request made by a
	 * request, and so on (`Context::callRoute()`, `redirectRoute()` served in place).
	 *
	 * What it stops is a route that reaches itself again through its sub-requests, which would
	 * otherwise recurse until the process dies. Sub-requests made one after the other are not a
	 * chain and are never counted. Each step is a whole request, so an honest page needs a few.
	 *
	 * @default 16
	 */
	'OZ_SUB_REQUEST_MAX_DEPTH'     => 16,

	/**
	 * How deep a chain of anonymous calls may go: a route called as nobody
	 * (`Context::callAnonymously()`) that calls another one, and so on, whatever the scopes.
	 *
	 * The same call made again inside itself is refused whatever this says, as a cycle; this bounds
	 * the calls that differ, each of them a whole request.
	 *
	 * @default 16
	 */
	'OZ_ANONYMOUS_CALL_MAX_DEPTH'  => 16,

	/**
	 * What `/robots.txt` answers: a class implementing {@see RobotsTxtProviderInterface}, given the
	 * request so it can answer per scope and per host. Override per scope
	 * (`scopes/{name}/settings/oz.request.php`).
	 *
	 * The default keeps every crawler out of everything (`User-agent: *`, `Disallow: /`).
	 */
	'OZ_ROBOTS_TXT_PROVIDER'       => DefaultRobotsTxtProvider::class,

	/**
	 * How long, in seconds, a CSRF token is accepted after it was issued.
	 *
	 * @default 86400 (24 hours)
	 */
	'OZ_CSRF_TOKEN_LIFETIME'       => 86400,

	/**
	 * Require a CSRF token (`_csrf` field or `X-XSRF-TOKEN` header) on unsafe requests
	 * (POST, PUT, PATCH, DELETE) authenticated by the session cookie. Routes and groups opt out
	 * with `->withoutCSRF()`; bearer and API-key requests, and requests without the session
	 * cookie, are never checked.
	 *
	 * @default true
	 */
	'OZ_CSRF_SESSION_DEFAULT'      => true,

	/**
	 * Cookie handing the session CSRF token to scripts (readable by JavaScript): axios and
	 * Angular read `XSRF-TOKEN` and send it back as `X-XSRF-TOKEN` on their own. Set to null to
	 * disable it; pages can always use the `csrf_token` template global.
	 *
	 * @default 'XSRF-TOKEN'
	 *
	 * @client the cookie a script reads its token from
	 */
	'OZ_CSRF_COOKIE_NAME'          => 'XSRF-TOKEN',

	/**
	 * Header in which a trusted proxy gives the client IP directly: 'CF-Connecting-IP'
	 * behind Cloudflare, 'True-Client-IP' (Akamai, Cloudflare Enterprise), 'X-Real-IP' (nginx).
	 *
	 * Only read when the TCP peer is listed in `oz.proxies`, so list the provider's IP ranges
	 * there too. When the header is missing or invalid, the client IP is resolved from
	 * `Forwarded` / `X-Forwarded-For`. The value is taken as-is: only set this when every
	 * request reaching a trusted proxy went through the provider that sets the header,
	 * otherwise a client can choose its own IP.
	 *
	 * @default null (disabled)
	 */
	'OZ_CLIENT_IP_HEADER'          => null,

	/**
	 * Allow to use X-OZONE-Real-Method (like X-HTTP-Method-Override) header to simulate other HTTP methods.
	 *
	 * For server that does not support HEAD, PATCH, PUT, DELETE...,
	 *
	 * @example: use X-OZONE-Real-Method: DELETE to simulate a DELETE request while sending a POST request.
	 *
	 * @client whether a client may override the method at all
	 */
	'OZ_REAL_METHOD_HEADER_ALLOWED' => true,

	/**
	 * Name of the header to use to override HTTP method.
	 *
	 * @default 'X-OZONE-Real-Method'
	 *
	 * @client the header a client overrides the method with
	 */
	'OZ_REAL_METHOD_HEADER_NAME'  => 'X-OZONE-Real-Method',

	/**
	 * Allow to use form discovery header to indicate that the request is a form discovery request.
	 *
	 * This is useful for clients that want to discover the form structure before submitting it.
	 *
	 * @client whether a client may ask for a form
	 */
	'OZ_FORM_DISCOVERY_HEADER_ALLOWED' => true,

	/**
	 * Name of the header to use for form discovery.
	 *
	 * This header is used by the client to indicate that the request is a form discovery request.
	 *
	 * Require RFC 8941 representation of boolean values. ?1 is true, ?0 is false.
	 *
	 * @client the header a client asks for a form with
	 */
	'OZ_FORM_DISCOVERY_HEADER_NAME' => 'X-OZONE-Form-Discovery',

	/**
	 * Name of the header to indicate that we want to bypass route handling and be in resume mode for a form.
	 *
	 * This header is not necessary at the end of the form resume flow, but it is necessary for the intermediate steps.
	 *
	 * Require RFC 8941 representation of boolean values. ?1 is true, ?0 is false.
	 *
	 * @client the header a client resumes a form with
	 */
	'OZ_FORM_RESUME_HEADER_NAME' => 'X-OZONE-Form-Resume',

	/**
	 * Name of the header to use for resumed form session reference.
	 *
	 * This header is used by the client to indicate that the request should use payload from a resumed form reference.
	 * The value of the header should be the resume reference provided by the server in a previous response.
	 *
	 * @client the header carrying the session's reference
	 */
	'OZ_FORM_RESUME_REF_HEADER_NAME' => 'X-OZONE-Form-Resume-Ref',

	/**
	 * Name of the header that carries the form resume action.
	 *
	 * Valid values: init, state, next, back, cancel, evaluate.
	 * When absent the action defaults to "init".
	 *
	 * @client the header carrying the action
	 */
	'OZ_FORM_RESUME_ACTION_HEADER_NAME' => 'X-OZONE-Form-Resume-Action',
];
