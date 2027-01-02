# OZone Framework — Developer Copilot Instructions

> All paths are relative to the repository root. Namespace root: `OZONE\Core` -> `oz/`.
>
> This file holds the rules, and what one read of the code does not tell you. Signatures, option
> lists and settings keys are documented where they live (phpdoc, `oz/oz_settings/`, `--help`):
> read them there rather than here.

---

## IMPORTANT

- **No hallucination or invention.** Read the actual source files before generating code, docs, or this file. Focus only on what can be directly observed in the codebase.
- **Keep this file current, and small.** When a change alters an API, a behaviour, a convention or a path described here, update this file in the same change (`CLAUDE.md` and `AGENTS.md` are symlinks to it). Refresh the phpdoc and OpenAPI texts the change touches too. Stale instructions are worse than none. Add rules and non-obvious behaviour; never copy here what the code already says (method lists, option tables, settings keys). **The two design laws below outlive every rewrite of this file**: shorten anything else first, and never summarise them away, soften them or drop their rationale.
- **DESIGN LAW 1 - OZone is identity centered, and coupled to no user entity.** `oz_users` is only the
  **default** auth user, one entry of `oz.auth.users.repositories`; a project authenticates whatever
  entity it registers, and that entity may hold **neither an email nor a phone** (a username of a
  messaging account, a national identity number, whatever an identity provider offers next). So
  framework code speaks `AuthUserInterface` and `AuthUsersRepositoryInterface`, never a generated user
  class: `OZUser` is named nowhere in `oz/` (sign-up, `oz auth-users` and the picture route reach a
  type's table through `AuthUsers` and `AuthUsersRepository`), and `grep -rn 'OZUser' oz/` finding
  nothing is the check that this still holds.
  An identifier **type is an open string** end to end (`getAuthIdentifiers()` is a free map,
  `getAuthUserByIdentifierType(string $type, string $value)`, and `AuthUsers::selectorForm()`
  constrains neither); `AuthUserInterface::IDENTIFIER_TYPE_*` are well known names, **not a closed
  set**. Never add a column, an enum, a flag or a settings key that assumes a credential kind -- there
  is deliberately no `email_verified` column and none is coming, because a marker like it would hold
  for `oz_users` and mean nothing for an entity that authenticates on something else: a project marks
  what it needs on its own entity or in the auth user data store. Give a project the means, never the
  assumption.
- **DESIGN LAW 2 - the default is the strict one.** Where a flow has a safe shape and a convenient
  one, OZone ships the safe one and a project loosens it through options and settings, or composes its
  own logic with its own classes, **at its own risk**. Never ship a permissive default because it is
  convenient, and never widen one to make a test or an example pass.
- **When a bug or issue is found, do not fix it directly** — ask for feedback and approval first. Open findings live in `ISSUES.md`; a fixed item leaves it, and its breaking changes go in `CHANGELOG.md` (Unreleased).
- No too verbose comment blocks on obvious code. Keep comments concise and focused on non-obvious insights or rationale.
- **Symlinks:** If `AGENTS.md` or `CLAUDE.md` do not exist, symlink them to `.github/copilot-instructions.md`.
- **Direct dependencies only.** Only use packages listed in `require` or `require-dev` of `composer.json`. Do not rely on transitive dependencies — they are not guaranteed to be present and can change without notice. An optional integration may use what `suggest` declares (`ext-redis`, `ext-memcached`, `ext-curl`, the server bridges' `ext-swoole` / `spiral/roadrunner-http`, and `phpunit/phpunit` for the test kit's `IntegrationTestCase` and traits), and must not need it until it is used; psalm reads the bridges' server APIs from `stubs/`.
- **Strict types.** Every PHP file starts with `declare(strict_types=1);`.
- **Indentation — IMPORTANT.** Use **tabs** (never spaces) for all PHP indentation. This applies to every generated or edited PHP file without exception.
- **"oz" casing.** When uppercasing "oz", always use `OZ`, `OZone`, or `ozone` — never `Oz` or `Ozone`.
- **Assertions.** Use snapshot assertions where they best convey expected output; use `assertEquals()` / `assertSame()` with inline values for simple or small structures. Never use third-party snapshot packages — only project-owned helpers.
- **Real services, never fakes.** Tests talk to real MySQL, PostgreSQL, Redis, MinIO, ClamAV and worker servers, run by `docker/compose.yaml`; never a hand-written stand-in for one.
- **Everything runs through `make`, in Docker** (section 20). Never create a `phpunit.xml`.
- **Static analysis.** psalm runs at level 4 with no baseline and `make lint` has no error: never add a baseline, or a suppression, to get there. Level 4 does not ask whether a PHP function's `false` / `null` return reaches a typed parameter -- a `TypeError` under `strict_types` -- so check such returns in new code; the level-3 checks the code passes stay errors (`psalm.xml`). `make cs` has 0 errors, and no `oz/` line exceeds 120 characters. Its warnings are accepted and not to be re-audited: long rows in the data files (`oz_schema.php`, the `lang/` catalogs) and in tests, the `@` of a call whose result is checked right after, and two scripts that define constants or helpers (`scope_build.php`, `run_benchmarks.php`).
- **A format we implement is tested against the format, never against our own reader.** `encode()`
  then `decode()` through the same package proves the two agree and nothing more: OZone's QR encoder
  wrote error-correction codewords that were wrong in fifteen of sixteen positions, and the round
  trip passed on every one of them for the encoder's whole life, because OZone's own decoder never
  checked them -- while no phone, browser or online decoder could read a single badge. What a format
  test asserts is the bytes the specification calls for, recomputed independently of the code under
  test (`tests/Services/QRCode/QRSymbolReader.php`, written from ISO 18004 and borrowing no table
  from the encoder), plus a committed fixture so a change in output has to be deliberate. The same
  goes for anything with a reader on the other side of a wire or a file: a signature, a token, an
  archive, an image header.
- **A guard says what is in progress, never what is finished.** A memo is written when its work
  ends, so while the work runs it reads as "not done": that is a memo, never a re-entrancy guard.
  Where the work runs a project's code -- a settings file, a plugin's `instance()`, a route
  provider, a type schema provider, a media type parser, a `remember()` factory, a scope's
  constructor reaching the logger -- claim the key on entry and clear it in a `finally`, and let a
  real cycle be an error that names it. `KeyValueStore::remember()` does this for every caller;
  `AbstractApp::getScope()`, `Plugins`, `ClassLoader::resolveLazyNamespace()`, `ApiDoc::get()` (which
  publishes before it loads), `Request::getParsedBody()` and `Settings::enterScope()` (another scope's
  settings, kept apart from the finished ones while they are put together) each do it for their own.
  Where the work is a key plus data a caller shrinks, a repeat is recursion: bound its depth by a
  setting instead (`OZ_SUB_REQUEST_MAX_DEPTH`, `OZ_ANONYMOUS_CALL_MAX_DEPTH`).
- **Request-scoped state belongs on the `Context`, never in a `static`**: a worker process serves many requests (section 2).
- **No Unicode shortcut characters in PHP comments or docblocks.** Use plain ASCII equivalents:

| use      | don't use   |
| -------- | ----------- |
| `->`     | `→`         |
| `<-`     | `←`         |
| `<->`    | `↔`         |
| `-->`    | `───▶`      |
| `>=`     | `≥`         |
| `<=`     | `≤`         |
| `!=`     | `≠`         |
| `*`      | `×`         |
| `/`      | `÷`         |
| `-`      | ` —` or `–` |
| `IN`     | `∈`         |
| `NOT IN` | `∉`         |
| `...`    | `…`         |

---

## 1. Architecture

OZone is a PHP 8.5+ service-oriented REST API and web framework.

| Layer         | Location                                 | Purpose                                                            |
| ------------- | ---------------------------------------- | ------------------------------------------------------------------ |
| Bootstrap     | `oz/OZone.php`                           | Static facade — entry points, router creation, installation checks |
| App contract  | `oz/App/AbstractApp.php`                 | Directory resolution, settings/templates sourcing                  |
| Request cycle | `oz/App/Context.php`                     | Per-request container — auth state, request, response, route info  |
| Runtime       | `oz/Runtime/`                            | How a request ends, where its response goes, server bridges        |
| Routing       | `oz/Router/`                             | HTTP router with guards, middlewares, rate limiting, forms         |
| Services      | `oz/App/Service.php`, `oz/Services/`     | Base controller class + built-in services                          |
| Auth          | `oz/Auth/`                               | Authentication methods, providers, services, events                |
| ORM/DB        | `oz/App/Db.php`, `oz/Columns/`           | Gobl ORM integration, custom column types                          |
| Forms         | `oz/Forms/`                              | Validation engine for route inputs                                 |
| CRUD          | `oz/CRUD/`                               | Access-controlled Gobl ORM event listeners                         |
| Settings      | `oz/App/Settings.php`, `oz/oz_settings/` | Layered PHP-file config system                                     |
| Hooks/Events  | `oz/Hooks/`                              | Lifecycle events (boot, request, response, finish, DB)             |
| Plugins       | `oz/Plugins/`                            | Plugin system with scoped source/settings/data directories         |
| Migrations    | `oz/Migrations/`                         | Schema versioning with diff-based migration generation             |
| REST          | `oz/REST/`                               | RESTful CRUD trait, OpenAPI doc generation                         |
| CLI           | `oz/Cli/`                                | Command-line tools built on `silassare/kli`                        |
| Sessions      | `oz/Sessions/Session.php`                | Cookie-based session management tied to `OZSession` DB entity      |

### Request lifecycle

```
vendor/autoload.php                # oz_bootstrap.php: ini, constants, helpers, and the error
                                   # handlers when a project is booting -- any of OZ_PROJECT_DIR,
                                   # OZ_APP_DIR (app/boot.php), OZ_SCOPE_NAME (the scope's
                                   # index.php) or OZ_CLI_PROJECT (oz/index.php) defined before
                                   # the require, and kept as OZ_BOOTING_PROJECT since three of
                                   # them get a fallback -- so boot-time errors are logged too, and
                                   # a tool that merely autoloads the package is left alone and
                                   # reads env() from its own process.
                                   # `oz doctor check` reports it when they went up late.
OZone::run($app)  /  OZone::handleRequest($request, $sink)   # one-shot  /  worker loop
  +-- bootstrap($app)              # once per process: plugins, BootHookReceivers,
  |                                # CRUD listeners, InitHook
  +-- Context::handle()
  |   +-- MaintenanceGate::hold()     # not a sub-request: held, served, or the secret link answered
  |   +-- RequestHook::dispatch()     # MainBootHookReceiver rejects disallowed origins here
  |   +-- Router::handle()
  |   |   +-- Route matching (static/dynamic, priority-ordered)  # held + no route -> 503
  |   |   +-- RouteInfo construction
  |   |   |   +-- $authenticator($routeInfo)   # a held request passes only as an administrator
  |   |   |   +-- callGuards()
  |   |   |   +-- runMiddlewares()
  |   |   |   +-- selectInterceptor()   # first interceptor where shouldIntercept() == true
  |   |   +-- $ri->checkRouteForm()     # skipped when an interceptor is active
  |   |   +-- RouteBeforeRun::dispatch()
  |   |   +-- Router::runRoute()        # effective handler -> Response
  |   |       +-- $ri->finalize($response)   # runs RouteInfo::onSuccess() callbacks on success
  |   +-- exceptions -> BaseException::tryConvert()->informClient()
  +-- Context::respond()
      +-- ResponseHook::dispatch()  # CORS and security headers added here
      +-- ResponseEmitter::prepare(), then emit() -- or the worker's response sink
      +-- FinishHook::dispatch()    # GarbageCollector, on 1 request in OZ_GC_PROBABILITY
      +-- Runtime::current()->terminate()   # exit, or unwind to the worker loop
```

`Context` is the request's facade: the context tree (root / current / parent / sub-request), router,
request, response and `handle()`. Its other concerns live in `Http\ClientInfo` (`client()`: IP,
host, trusted-proxy check, origin, CORS headers), `App\ContextAuth` (`authState()`), `App\Navigator`
(`navigator()`: redirects, sub-requests, anonymous calls, the redirect history per root context) and
`Http\ResponseEmitter`. The `Context` methods that delegate to them (`getUserIP()`, `auth()`,
`redirect()`, `callRoute()`, ...) are permanent, not deprecated. `Request` delegates body parsing to
`Http\RequestBodyParser` (`Request::registerMediaTypeParser()`) and the method override to
`Http\MethodOverride`.

---

## 2. Bootstrapping, Runtimes and Workers

**Entry points**: `OZone::run(AppInterface $app): never` in a scope's `public/{scope}/index.php`;
`OZone::handleRequest()` in a worker loop; `oz/index.php` -> `Cli::run($argv)` for the CLI. The
project's app class (extends `AbstractApp`) is `app/app.php`, which `Utils::isProjectFolder()` looks for.

**Boot hook receivers** (`oz.boot`, `BootHookReceiverInterface::boot()`) run early — **the database
and context are NOT available yet**: only register event listeners there. `InitHook` fires at the end
of `OZone::bootstrap()`, with the database available.

**The database is initialized when first used**: `db()`, or a generated ORM class being loaded
(`Db::initOnFirstUse()` makes each ORM namespace a lazy `ClassLoader` namespace: its first class
initializes the database, then loads from where Gobl generated it). A request that never touches the
database never builds the schema. **Never load an ORM class — a constant counts — while registering
routes or in `boot()`**: it initializes the database for every request (`AuthorizationService` names its
route parameter `REF_PARAM` for that reason). On the command line `OZone::bootstrap()` initializes it,
and a schema that fails to prepare is recorded in `OZone::getDbInitError()` instead of being fatal, so
`oz doctor check` and `oz migrations rollback` still run on a broken project; anything that then touches the
database throws it (`Utils::assertDatabaseAccess()`).

`OZ_OZONE_IS_CLI` is `PHP_SAPI === 'cli'`: ask `OZone::isCliMode()` instead, which means "there is
no HTTP client to answer" and comes from the runtime — a worker runs under the `cli` SAPI and is not
a command line.

**Reporting a diagnostic may never replace it** (`ErrorUtils`). PHP does not re-enter an error
handler, and throwing out of an exception handler or a shutdown function is fatal, so each of the
three catches its own failure and says it through `php://stderr` instead. What that guards against is
not hypothetical: the logger is resolved lazily, a process out of descriptors could not autoload it,
and the resulting "class not found" was thrown from the line that had raised the original warning --
straight into that line's own `catch (Throwable)`, which took it for its own failure. Both the
diagnostic and what it was about were gone. The logger's classes are therefore loaded when the
handlers are registered, while the process is still whole, and nothing added to a handler may assume
it can log, allocate or open a file.

### How a request ends: the runtime

How a request ends is the runtime's decision (`oz/Runtime/`, `Runtime::current()`). `Context::finish()`
flushes, dispatches `FinishHook`, then asks the runtime to stop:

| Runtime          | When                                                 | `terminate()`            | `isConsole()` |
| ---------------- | ---------------------------------------------------- | ------------------------ | ------------- |
| `CgiRuntime`     | PHP-FPM, mod_php, the built-in server                | `exit`                   | false         |
| `ConsoleRuntime` | the `oz` command line                                | `exit`                   | true          |
| `WorkerRuntime`  | FrankenPHP worker mode, RoadRunner, Swoole, ReactPHP | throws `RequestFinished` | false         |

`terminate()` is `: never` under all three, and that is a **published contract**: `respond()` and
`finish()` are `: never`, so a handler, guard or view — in an application as much as in the
framework — may respond and then fall through to a throw or a `return` it expects to be unreachable
(`MainBootHookReceiver` throws right after the welcome page; `Navigator::redirectRoute()` ends in
`respond()`). A worker therefore **unwinds** rather than skipping the exit, which would run every one
of those lines. `Context::handle()` re-throws `RequestFinished` ahead of its generic
`catch (Throwable)`. **Never catch `Throwable` around a `respond()` without re-throwing
`RequestFinished`**, or a worker turns an answered request into an error.

`Runtime::detect()` asks about the worker loop **first** — `frankenphp_handle_request()`, `RR_MODE`,
or `OZ_RUNTIME=worker` — and only then about `PHP_SAPI`: RoadRunner, Swoole and ReactPHP run under
the `cli` SAPI, and a console runtime answers a 404 by printing it and killing the worker. An
installed extension is never evidence; an unrecognised loop declares itself with
`Runtime::set(new WorkerRuntime('name'))`.

### Where the response goes: worker servers

`OZone::handleRequest(HTTPEnvironment|Request|null $request = null, ?ResponseSinkInterface $sink = null)`
is the worker entry point: it gives the request its own context tree, answers it, and releases what
belongs to it whatever happened (`OZone::endRequest()`), keeping process-wide configuration (routers,
settings, database, registries).

**Per-request state kept outside the `Context`** — a static, a singleton, a memoized value — releases
itself on `Hooks\Events\EndRequestHook`, from a listener registered once in a boot hook receiver's
`boot()`: the framework's own (`ApiDoc`, `BaseException`'s already-handled flag, the runtime cache)
in `MainBootHookReceiver::boot()`, an application's in its own. `endRequest()` dispatches it (before
and after each request under a worker: listeners must be idempotent), then releases the context tree
last, even if a listener throws. Better still, keep no context at all: a long-lived object reads the
current request with `context()` when it needs it (`ApiDoc`, the CRUD listeners). Per-request
memoization goes through `CacheRegistry::runtime()`, which is released that way — never a function
`static`, which lives as long as the process.

**State kept in the session store** (`Context::requireAuthStore()`) is written back as the keys the
request changed, so two overlapping requests keep each other's writes. The store **records each
write as it is made** (`Stores\RecordingStore`) rather than having it worked out at the end by
comparing documents: that comparison had to decide what a writer meant, the values never held the
answer, and every reading of it that came out wrong wrote a branch where one key was meant and took
a concurrent write with it. Three rules follow, and all three have been paid for:

- **State kept per entry goes through a branch handle**, `requireAuthStore()->entries(BRANCH)`, which
  writes and removes one entry at a time and treats the key as a member's name whatever it looks like
  (`oz_upload_files.<ref>`, `oz.link_to_cfg.<key>`). `remove('<branch>')` or assigning a branch a
  whole value still replaces every entry in it, which is what `tests/Stores/SessionStoreKeysTest.php`
  fails on. A new branch of per-entry state is declared there.
- **A write must go through the store.** Reaching the data with `getData()` and changing it in place
  is not recorded; it is noticed rather than lost (the change is worked out the old way and logged),
  but it is a bug to rely on. `oz_sessions.data` is declared `patchOnly()`, so an UPDATE that cannot
  be sent as paths raises instead of quietly undoing another request's write.
- **A value from the request is checked before it becomes part of a dot path.** php-utils refuses to
  read a plain path segment holding anything outside `^[a-zA-Z0-9_]+$`, so concatenating an unchecked value
  into a key raises out of the store and comes back as a 500. A route pattern does it
  (`->param('key', '[a-z0-9]{32}')`), or the handler does it before the first store call.

A server that hands requests over as objects (RoadRunner, Swoole) passes the `Request` it built and a
**response sink** (`Runtime\Interfaces\ResponseSinkInterface`): the finished `Response` object goes
to the sink instead of `header()` / `echo`. The sink is called exactly where the response would be
written — after `ResponseHook` and `ResponseEmitter::prepare()`, before `FinishHook` — and a
sub-request answers through its root's (`Context::getResponseSink()`). With a sink, `finish()` does
not flush PHP's output (under RoadRunner that output is the protocol pipe), and the last-resort error
page of `BaseException::criticalDie()` goes to the sink too. A sink reads the body with
`ResponseEmitter::bodyChunks()`, which honours a byte range and never loads the body whole.

Building the request: `HTTPEnvironment::fromParts($method, $uri, $headers, $server)` derives the CGI
variables (`$server` wins: `REMOTE_ADDR` must be the TCP peer, since the trusted-proxy check reads
it), then `Request::createFromHTTPEnvironment($env, $body, $parsed_body, $uploaded_files)`. **Given a
body, the request did not come through PHP: `php://input`, `$_POST` and `$_FILES` are never read.**
Uploads a server parsed are not PHP's, so they are built with `sapi: false`
(`UploadedFile::fromFilesArray($files, false)`), which moves them with `rename()`.

Bridges (`oz/Runtime/Bridges/`), each declaring its `WorkerRuntime`:

| Bridge                           | Needs                    | Notes                                                                                  |
| -------------------------------- | ------------------------ | -------------------------------------------------------------------------------------- |
| `FrankenPhpBridge::serve($app)`  | FrankenPHP worker mode   | FrankenPHP resets the superglobals per request: no sink                                |
| `RoadRunnerBridge::serve($app)`  | `spiral/roadrunner-http` | Is the sink; streams bodies above 1 MiB through the worker                             |
| `SwooleBridge::attach($s, $app)` | `ext-swoole`             | Bootstraps in each worker's `workerStart`, never before the fork; turns coroutines off |

`make test-runtimes` serves OZone from real FrankenPHP, RoadRunner and Swoole containers and tests it
over HTTP (`tests/Runtime/Servers/`); `tests/Runtime/WorkerLoopTest` runs `tests/Support/worker_loop.php`
as its own process, with and without a sink.

Anything request-scoped belongs on the `Context`: `Router::runRoute()`'s route trail lives on the
root context's `Navigator` (what it bounds is the depth of a chain of sub-requests, never how many a
request makes), and `BaseException::$just_die` says only that a report is being made, for that
reason; a context records the output buffer level it began at, and an error answer drops only the
buffers above it, never its caller's. The
same goes for a context captured at boot: `bootstrap()` builds its context from a mock environment
under a worker (there is no request yet) and `handleRequest()` releases it, so nothing may keep it:
CRUD listeners read the request being handled when an event fires (section 11).

A throwable that escapes the loop itself — bootstrap, the loop, a bridge; `handleRequest()` answers
every request's — is written to stderr by the global exception handler, which then exits 1, so the
server reports why its worker died.

---

## 3. State Directories: `data/` and `.ozone/`

**`data/` must be consistent across instances, persist, and be backed up. `.ozone/` is per instance
and may be deleted at any time** (build output, caches, logs). `Scopes\StateLayout` owns the layout
inside `data/`: **scope first, then kind** — as `scopes/{scope}`, `public/{scope}` and
`.ozone/cache/{scope}` already read, and so that the whole of a scope's state is **one subtree**: one
path to move, mount, measure, back up or remove. A per-kind rule stays one glob over the scopes
(`data/{scope}/tmp-fs`), which is the form a backup exclude takes anyway.

| Path                    | Accessor                   | Holds                                                |
| ----------------------- | -------------------------- | ---------------------------------------------------- |
| `data/{scope}/settings` | `getStatefulSettingsDir()` | stateful settings (`Settings::set()`)                |
| `data/{scope}/files`    | `getPrivateFilesDir()`     | private files (`PrivateLocalStorage`)                |
| `data/{scope}/static`   | `getPublicFilesDir()`      | public files, reached through the `static` symlink   |
| `data/{scope}/tmp-fs`   | `getTempDir()`             | `TempFS`: chunked uploads, accepted `ValidatedFile`s |
| `data/{scope}/state`    | `getStateStoreDir()`       | file-backed durable state                            |

`{scope}` is `ScopeInterface::getStateSlug()`: `root` for the application, the scope name, or
`plugins/{name}`. Logs are `.ozone/logs/ozone.{scope}.log`, rotated (`OZ_LOG_MAX_FILES`); a scope's
cache is `.ozone/cache/{scope}/`, the same slug.

- **The root is `$scope->getDataDir()`**, not a fixed `{project}/data`: the application's `data/`
  unless an app or a single scope overrides it, so one host's instance can keep its state outside the
  project and one scope can keep its own apart. `StateLayout` always asks the scope, never `app()`.
- **`data/` is never created automatically** — it is the volume a deployment mounts, so a node whose
  disk did not come up says so. Everything _inside_ it is created on demand.
- **The first level of `data/` is one namespace**, shared by the scopes and by `plugins/`, so names
  are checked before anything writes: `StateLayout::scopeNameFault()` refuses `root` (the
  application's own slug), `plugins`, a state kind's name, and anything that is not a plain slug
  (`[a-z0-9-]`, `StateLayout::SLUG_PATTERN`) — `.` and `..` among them. `oz scopes add` reports it and
  `SubScope`'s constructor throws. `StateLayout::pluginSlugFault()` does the same for a plugin's name
  once slugged, and `Plugins::scopeOf()` refuses two plugins whose names slug alike: they would share
  one state directory and read each other's settings.
- **Public files go through a symlink**: `{document root}/static` -> `data/{scope}/static`, created by
  `oz project create`, `oz scopes add` and `oz project link` (after a clone or a deploy: the links are
  not version-controlled). PHP never depends on it; `StateLayout::link()` is idempotent and reports
  `blocked` rather than deleting real content in the way.
- **`App\InstanceLayout` owns `.ozone/`, split by lifetime**: `build/` is what `oz project build`
  produces and a request fills in when no build has run (the compiled `.env`, the settings bundles,
  the route tables, the class map, the preload list, `build.php` -- what the last build compiled, read
  by `oz doctor check` -- and the generated ORM classes) — all derived from the
  release's code, so a deployment may drop it whole and pay only a rebuild; `cache/{scope}/` is what a
  request fills on demand (image renditions, compiled templates, a file store's disposable entries)
  and may be dropped mid-flight; `logs/`; and `preload.php`, which stays directly under `.ozone/`
  because `opcache.preload` points at that one path for every release. `ProjectBuilder::clear()`
  removes build output only. In a deploy root a release's build directory goes with
  the release: the deploy's prune step removes both, `oz project build` collects one a release
  removed otherwise left (`pruneOrphans()`), and the unkeyed output of an older OZone once every
  release on disk has a build directory of its own (`pruneUnkeyed()`). A release name used before
  -- its directory or its build directory still there -- is refused before the checkout.
- `example.com/static/x` and `scope.example.com/static/x` are different files, and either may hold what
  no DB row tracks. But **`OZFile` rows resolve against the root pool** (a row has a storage name and a
  `Y/m/name` ref, no scope), so the local drivers use `app()->getPublicFilesDir()` /
  `getPrivateFilesDir()`: a scope's own pool is never an `OZFile` storage target. The root pool is
  linked from `public/static` only, which no scope's vhost serves, so **a direct link
  (`OZ_PUBLIC_URI_DIRECT_ACCESS_ENABLED`) is built on `OZ_PUBLIC_FILES_BASE_URL`**, where the
  project says it exposed that directory, and never on the request's host: there is no default, and
  direct access without a base throws (`oz doctor check` fails on it).
- **`FilesManager::cd()` moves the manager in place**: never walk one that was passed in
  (`StateLayout::dirAt()` builds a fresh one for that reason).

---

## 4. Settings

`OZONE\Core\App\Settings` (final, static). Groups are PHP files returning arrays, loaded from
`oz/oz_settings/` then the app's sources; **the last source wins per key**. Group `foo.bar.baz` is
`foo.bar.baz.php` (dots are literal); `foo/bar.baz` is `foo/bar.baz.php`. Merging
(`Settings::applyMergeStrategy()`): a group's own keys merge, so overriding one in `{app}/settings/`
keeps the others, and by default a **list is one value: a source that declares one replaces it whole**.
A key a source does not mention keeps the value another gave it, so a rule is emptied with `[]`, never
by leaving it out.

**A key may say how it is merged**, in the file that owns it, under `Settings::MERGE_KEY` (`@merge`),
which never reaches the values:

```php
return [
    Settings::MERGE_KEY => ['OZ_CORS_ALLOWED_HEADERS' => Settings::MERGE_APPEND],
    'OZ_CORS_ALLOWED_HEADERS' => ['accept', 'content-type'],
];
```

- `default` — a map merges key by key, anything else is replaced.
- `append` — lists are appended: for what every source adds to (CORS headers).
- `replace` — always the later value, whatever its shape.
- `lock` — **no source after this one may change the key**, and one that tries fails loudly;
  `Settings::set()` refuses it too. What an allow-list wants (`OZ_REDIRECT_ALLOWED_HOSTS`): a plugin
  loaded after the application cannot widen it. A later source may **tighten** a strategy (add a lock)
  and never loosen one, which is what makes the lock worth anything.
  Each file in `oz/oz_settings/` documents its keys.

- `Settings::set()` / `unset()` write the **stateful** directory by default (`data/{scope}/settings/`),
  for runtime overrides that must not touch version-controlled files; `$stateful = false` writes the
  **source** directory (`app/settings/`, `scopes/{name}/settings/`), for dev-time scaffolding
  (`oz services generate`, `oz settings set --source`).
- **A value read from the environment is `env_setting('NAME', default)`** (`App\EnvSetting`), never
  `env()` in a settings file: the group keeps the call, resolves it when read (`load()`, `get()`)
  and writes it back as the same call when another key is set, where an `env()` call was frozen into
  the literal it read. In a project the environment is its `.env` (`Env` reads the process's
  variables only where there is no project).
- In production outside the console, each **source** directory is read from a compiled bundle
  (`.ozone/build/{release}/settings/`) named after the directory, OZone's version, the `.env`
  signature and the directory's mtime; stateful ones (`Settings::addSource($dir, true)`) are always
  read file by file. A settings file returns plain data (one holding an object leaves its directory
  unbundled) and may read `env()`: `.env` is read through a compiled copy
  (`.ozone/build/{release}/env/`, named after its content), and editing it gives new bundles.
  Compiling a bundle runs every file of the directory, so it catches every **exception** and reads
  the directory file by file instead -- but it **records why** (`Settings::warmBundles()` answers the
  reason per directory), because the catch-all swallowing what it was not written for is how a
  descriptor exhaustion came out as a build one settings bundle short, reported as a success. An
  `Error` is not caught there: a stack exhausted or a call to something missing is a fault, not a
  directory that cannot be bundled.
- **A settings file may read another group** -- `return ModuleRegistry::apiServices();` in
  `oz.routes.api.php`, where the registry reads `your.modules` -- and **may not read its own group**,
  which answers with a `RuntimeException` naming it. Running a group's file is `require`, so the read
  lands inside the load that is running: every memo of `Settings` says what is *finished*
  (`$settings_groups` after `mergeGroup()`, `$source_bundles` after `compileBundle()`), so what is in
  progress is registered on entry instead (`$loading_groups`, `$compiling_sources`) and a nested read
  of a directory being compiled is served file by file. Without those two registers the nested read
  started the same compile again, once per turn, each turn opening the directory: a deploy's scope
  build reached 65 530 handles on one `app/settings` and 4 GB of heap, and was killed.
- **Every build output goes under `.ozone/build/{release}/`**, through
  `InstanceLayout::releaseBuildPath()` / `releaseBuildDir()`: the compiled `.env`, the settings
  bundles, the route tables, the class map, the preload list, `build.php` and the generated ORM
  classes. `.ozone/`
  is shared by the releases of an `oz deploy` root, and the shape of what a build writes comes from
  that release's `vendor/` -- a generated query class's constants are typed by the Gobl installed
  there -- so a release that read another's build output died at bootstrap on a constant it could not
  redeclare. Never build a path under `build/` by hand; a new build output goes through the helper and
  is keyed because of where it lands.
- **`oz.config` is blacklisted**: no runtime edit.
- **A key is documented where it is declared, and the schema is read from there.**
  `App\SettingsSchema` reads the settings files as text (`token_get_all()`), because a key's block
  comment sits inside the returned array and belongs to no declaration, so nothing reflective
  reaches it; `oz settings export` is its command. A group whose keys are expressions is a **map**,
  listed by name and never run. A default is answered **resolved** (`1000 * 1000`, a class constant)
  unless the declaration calls `env()`, which on a configured machine resolves to the deployment's
  secret: then the source text is answered and the value never is. The schema reads OZone's own
  source directories alone, so a project's file is not run for it.
- **`@client` in a key's own comment says a browser may read it**, and `oz settings export --client`
  answers those keys with the values the project resolves -- what a front end reads instead of
  holding a copy of a default that an override would leave behind. Marked beside the key and not in
  a list, because a list is a second thing to keep in step. **A key marked for the client and read
  from `env()` is an error**, not an entry: a secret marked by accident would reach every browser,
  and a value meant for one belongs written in the file. Adding a mark widens what every browser
  sees, so it is a deliberate act (DESIGN LAW 2).
- `SettingsGroup` is `@internal`: never use it directly.
- Every message code must be in both `lang/oz.en` and `lang/oz.fr` (`tests/Lang/CatalogTest`).
- **A language the request carries is request scoped; only a choice is kept.** A `{lang}` route
  parameter sets `Context::getLanguage()` through `Polyglot::useLanguage()` and is never stored: the
  path says which language to answer in completely and says it again next request, so remembering it
  buys nothing and costs a session for every anonymous visitor -- two cookies, a row per page view,
  and a `Set-Cookie` no shared cache may store, which is a 0 % hit rate for a micro-cache and a
  cross-visitor leak for one that stores it anyway. `Polyglot::setUserLanguage()` keeps the session
  and is for a visitor who picked a language in a switcher. `getLanguage()` reads the request first,
  then the stored choice, then `Accept-Language`, then the default.
- **The API sends message codes, never text**: a client translates them from `oz lang export --json`
  (`Polyglot::exportCatalogs()`), the catalogs of the enabled languages merged as `Polyglot` reads
  them, the texts raw (`{var}`, `{var | filter}` and `{{KEY}}` are the client's to resolve), with the
  default language and the declared filter names, each of which the client must implement too.
  Placeholders are filled **in one pass** (a value is never read for placeholders); a missing text, or
  a language without a catalog, falls back to the default language, then to the key itself.
- **One message syntax for every catalog** (`Lang\Message\`, described in `MessageParser`'s
  docblock): a client of the API implements the same parser, so a change to it is a change to a
  contract. Plural categories come from ext-intl only (`PluralRules`); without it a category never
  matches, by design, and the browser, which always has rules, still agrees on `=N`, the comparisons
  and `other`. Compare numbers with casts, not `==` (the fixer's `strict_comparison`).
- `oz.proxies`: IP or CIDR => bool, `false` wins. Forwarding headers are only read from these peers.
- `OZ_REDACT_SENSITIVE_DATA` (`oz.logs`) is a safety net, on in production (`ENV_MODE=production`) —
  never put passwords, tokens or raw payloads in exception data.
- In production, schedule `oz cron run` every minute or run `oz cron work` (section 16): requests then
  leave both the due tasks and the garbage collection to it, by themselves.

---

## 5. Routing

Routes are registered by `RouteProviderInterface::registerRoutes(Router $router)`, enabled in
`oz.routes` (both routers), `oz.routes.api` or `oz.routes.web`. Route options (`name()`,
`withAuthentication()`, the guard shortcuts of `Router\Traits\RouteGuardShortcutsTrait`,
`middleware()`, `guard()`, `interceptor()`, `form()`, `withCSRF()` / `withoutCSRF()`, `resumable()`,
`param()`, `priority()`, `rateLimit()`, `host()`) chain on the route or on a `group()`.
`Router::map()` takes an optional `$parent` (`RouteSharedOptions`): any route can then act as the
parent of another, sharing path, name, guards and middlewares without a group block.

- Params: `/users/:id` captures `[^/]+` unless constrained with `param()`; read with `$ri->param('id')`.
  A param pattern (and a global param's) is a portable pattern body (`PortablePattern`), and a route's
  regex runs as one (`Route::getRegExp()`, flags `uD`): clients check values with it.
  Named routes build URIs: `$context->buildRouteUri('route:name', ['id' => 42])`.
- **Hosts**: `host('{tenant}.example.com')` (innermost wins) restricts a route to a request host
  (`$uri->getHost()`, matched case-insensitively); its params join the route's (default `[^.]+`, one
  label; a path param's name is refused). No host declared matches any host, and a route declaring
  none never beats, at equal priority, one declaring a host (`Router::routePriorityComparator()`).
  `buildRoutePath()` stays a path: the host decision is `Router::buildRouteHost()`, which
  `Context::buildRouteUri()` and `redirectRoute()` apply. A sub-request (`callRoute()`) stays on
  the host being served; an anonymous call (`callAnonymously()`, section 13) is sent to its scope's
  `OZ_DEFAULT_ORIGIN`. The API doc gives such a route an operation-level `servers` entry
  (`OperationBuilder::documentHost()`).
- **Custom domains** (`Domains\CustomDomains`, `oz_domains`, off unless `OZ_CUSTOM_DOMAINS_ENABLED`):
  an attached domain is matched as the host its pattern builds with its values
  (`CustomDomains::routingHost()`, which `Router::handle()` and `buildRouteHost()` read instead of
  the URI's host), so a link to the same tenant keeps the domain. Whether it reaches is asked of the
  domain (`/.well-known/oz-domain`), never of its DNS. Its certificate is put in place by
  `oz domains certify`, as root, through the provisioner's per-host steps (`--tls-http`): requests
  and cron never run anything privileged.
- Not found -> `RouteNotFound` -> `NotFoundException`; wrong method -> `RouteMethodNotAllowed` ->
  `MethodNotAllowedException`, except an OPTIONS preflight, which passes.
- **Interceptors** (`RouteInterceptorInterface`) run after guards and middlewares; the first, by
  priority descending, whose `shouldIntercept()` is true replaces the handler, and **form validation
  is then skipped** (`getCleanFormData()` is empty). It is **selected** after the guards and before
  the middlewares (`$ri->getInterceptor()`), which is how `rateLimit()` counts a form discovery
  against a cheaper per-IP limit of its own (`OZ_FORM_DISCOVERY_IP_RATE`) and never against the
  route's, while a resume is counted as a submission. Two are always injected:
  `FormResumeRouteInterceptor` (priority 1: a resumable route with `X-OZONE-Form-Resume: ?1`) and
  `FormDiscoveryRouteInterceptor` (priority 0: `X-OZONE-Form-Discovery: ?1`, when
  `OZ_FORM_DISCOVERY_HEADER_ALLOWED`). Those checks are on `Request`, not `Context`.
- `Route::key()` is a route's stable identity across requests; per-route state (route-bound form
  sessions, the `Form::resumable()` cache, per-route rate limits) is keyed by it. A route not named
  explicitly is auto named from its methods, host and path (`route_{xxh3}`,
  `RouteOptions::localName()`), derived when read and never from registration order; two such
  routes of one definition are refused.
- **Route table** (production, outside the console; each route with its host pattern):
  `OZone::createRouter()` routes through a `Router\RouteTable` kept in the scope's cache dir, its
  file named by the release (project dir), the providers, the mtimes of the application's and the
  scope's stateful settings dirs (`Settings::set()` touches the one it writes), and what each
  provider's `routesVersion()` answers:
  null for routes written in code, a cheap version of the data for routes built from data (files
  edited on the server, rows), so a change to that data compiles a new table. The first router of a
  release registers every provider and saves the table (`Router::compileTable()`); the next ones
  register at once only the providers that do more than map routes (no route, or a global parameter),
  then per request the provider of the matched route or of a route looked up by name
  (`Router::registerProviders()`); `getRoutes()` registers them all. A table whose route disagrees with
  the code is deleted and the router registers everything. So a provider's `registerRoutes()` maps
  routes and nothing else a request could depend on, whatever other provider ran before it.
- **Per-request reactions use `RouteInfo::onSuccess()`** (`@internal`; run by `finalize()` once the
  handler succeeded), never a `ResponseHook::listen()` registered during a request: listeners live for
  the process and would pile up in a worker (`tests/Hooks/ListenerAccumulationTest`).
- `RouteSharedOptions::resolved()` merges a route's options with its groups' (lists outermost first;
  params and interceptors by name; CSRF, resume and form declaration from the innermost level that
  sets them). It is cached, and any option change anywhere invalidates every cache.
- Route names: OZone's use the `oz:` prefix; projects use their own (`myapp:resource.action`).
- **A route name is unique**: a second route with a taken name is refused when routes are listed, the
  table compiled, or every provider registered (`Router::assertUniqueNames()`), never per request once a
  table routes them. `oz routes export --json` (`Router\RouteExport`) lists the explicitly named routes
  for clients, which call routes by name, never by path.

---

## 6. Services, Views and Templates

`App\Service` (abstract) implements `RouteProviderInterface` and `ApiDocProviderInterface`; its
constructor takes `Context|RouteInfo`. `respond()` builds the JSON envelope from `$this->json()`:
`{error, msg, data, utime, stime}` (`stime`: session expiry, when applicable). **Every answer has that
shape**: an error built from an exception (`BaseException::getJSONResponse()`), a route guard, an
authentication challenge, the cron endpoint and a command's `--json` output too.

**Never write a JSON body by hand.** `Response::withJson()` takes what `JSONResponse::toEnvelope(?Context)`
built, which is the one place `utime` and `stime` are added: anything answering `withJson(['ok' => true])`
invents a shape no client reads.

`Web\WebView` renders HTML: `setTemplate('oz://path/to.blate')->inject([...])`; the context reaches
templates through `BlatePlugin::CONTEXT_INJECT_KEY`.

`Web\BlatePlugin` is **`@internal`** — never reference it from application or plugin code. Its
`register()` runs from `.blate.php` at the project root (picked up by `Blate::autoLoad()`, generated
once per project, and must call `BlatePlugin::register()`) and registers the template helpers
(`setting`, `env`, `log`, `t`, `uri`, `route`) and globals (`request_uri`, `base_url`, `lang`, `dir`,
`project_name`, `project_initial`, `oz_version`, `oz_version_name`); its `boot()` defers to Blate's first use (`Blate::onFirstUse()`:
a template compiled or rendered) loading the framework's and the project's `.blate.php` and setting the
cache directory, so a request that renders no template does no Blate work -- Blate's own built-ins are
registered on first use too.

`FS\Assets` owns the `oz://` protocol: `Assets::localize()` resolves `~core~` (framework) and
`~project~` prefixes, then scans the sources `Assets::addSource()` registered (a plugin adds its
templates there).

### Default pages and messages

Every page OZone renders extends `oz.page.layout.blate`; every email `oz.mail.layout.html.blate`. CSS
is BEM on `--oz-*` variables in `oz.css`; a project themes through its own `oz.theme.css`, never by
copying `oz.css`. A page that ends a flow links to the project's sign-in route when `oz.auth` names
one (`OZ_AUTH_SIGN_IN_ROUTE`), so a project adds the way onward without overriding the template.
Emails cannot use CSS variables: their theme is `OZ_MESSAGING_MAIL_THEME`. Every text is a lang key
(`oz.en` and `oz.fr`), never literal English. In a template, `$$` is an object: pass `$t()` an array
(`oz_vars`, `oz_error_vars`, or `$map()`). Hand a template plain values, not objects whose setters it
would read as properties (a `Field` gave `hidden()`, always true).

---

## 7. Forms & Validation

Forms attach to routes with `->form(...)`: a `Form` instance, a factory callable, a
`RouteFormDeclaration`, or a resumable form provider class (**not** a `Form` subclass name).
`RouteInfo::checkRouteForm()` validates after guards and middlewares, only when no interceptor
handles the request; the result is `$ri->getCleanFormData()`.

Field helpers (`FieldContainerHelpersTrait`: `string()`, `int()`, `email()`, `file()`, `enum()`, ...)
take `required` as second argument and return the `Field`, so field options chain; type options go
through `Field::configureType(static fn (TypeString $t) => $t->min(2))`, whose callback must be typed
for the field's type class (`TypeError` otherwise).

- **Raw and clean data never mix.** `Form::validate()` threads a `FormValidationContext`
  (`getUnsafeFormData(): FormData`, `getCleanFormData(): FormDataClean`). `FormDataClean` does not
  extend `FormData`; each `RuleSet` declares the side it reads (`RuleSetDataType`): `expect()` reads
  UNSAFE data before fields are validated; `ensure()`, `Field::if()`, `Fieldset::if()` and
  `TypesSwitcher::when()` read CLEANED data.
- **Declaration order is load-bearing, and enforced.** Cleaned values are written as they are
  produced — root fields in declaration order, then fieldsets in declaration order — so a condition
  can only read fields validated before it; reading a later field of the same pass throws
  (`FormValidationContext::assertReadable()`). Fields from outside the pass (an earlier wizard step)
  or of a skipped fieldset are fine.
- **Refs are identity.** Fields and fieldsets are keyed by ref (`address.street`), stable across
  requests; rule sets have refs too (`checkout.@expect[0]`, `checkout.promo@if`). `Form::merge()`
  clones and keeps the original parent, and **throws on a colliding ref**: name forms whose refs
  would collide.
- **Every rule set is sent to the client**: a form's `expect()` and `ensure()`, a static
  fieldset's own, the conditions. A server-only one, holding an `AsyncValue::secret()`, serializes as
  `{ref, $secret: true}` and is resolved through the form session `evaluate` endpoint (a switcher's
  secret branches too, in `switchers`); a literal
  operand is sent as it is, so a value the client must not see belongs in an `AsyncValue::secret()`.
- **A refused form names what refused it**: `InvalidFormException` data carries `field` (the
  ref) for a missing or refused value and `rule` (the set's ref) for a failed rule set, which a client
  maps onto what it rendered from the bundle. What caused it (`_suspect`, `_rule`) stays private.
- **A field built from a foreign column says its relation** (`Form::fromTable()`): `relation`
  `{name, entity, host, candidates}` in the bundle, `null` for a field holding no key, so a client
  draws a picker of the target's records -- through the relation's candidates where it offers them.
  Of the relations over the column, the one offering candidates when exactly one does, else the only
  one, else none. A **morph pair** stays two fields: the key carries `morph: {type_field, host,
  targets}` (one target per morph relation over the pair: `{type, entity, relation, candidates}`;
  the shapes are `Field`'s psalm types `FieldRelation` and `FieldMorph`) and the
  type carries `morph_of`, for one control that picks the type, then a record of it.
- **A table's texts have keys derived from its names** (`Lang\EntityTexts`, which owns the
  convention): `ENTITY.<TYPE>.SINGULAR|PLURAL|DESCRIPTION|CHOOSE` and
  `ENTITY.<TYPE>.COLUMN.<NAME>.LABEL|DESCRIPTION|HELP`, upper-cased morph type and short column name.
  `oz db build` writes what the default catalog misses into the project's catalog, from the schema's
  texts or the readable name, and never rewrites a key that is there. `Form::fromTable()` labels a
  field by its key when the catalog holds it, a key in the column's meta wins, else the meta's text.
  A text written in the meta is in the default language; a meta value that is a key is an override.
  OZone's own tables have theirs in `lang/oz.en` and `lang/oz.fr`, written for readers: a table or a
  column added to `oz_schema.php` needs both, or `tests/Lang/EntityTextsTest` fails.
- **Two numbers are the same when they are equal**: `eq`, `neq`, `in` and `not_in` are strict,
  except between an int and a float (`Rule::same()`), so a rule's literal need not match the PHP type of
  the field's clean value, and a client reading the rule from JSON (which writes `3.0` as `3`) agrees.
- **A rule on a cleaned value uses an operator its field's type allows**, as a Gobl filter does
  (`TypeInterface::getAllowedFilterOperators()`: a boolean has no order). `Form::validate()` and
  `Form::toArray()` refuse a violation with a `RuntimeException` (`RuleSet::assertOperatorsFit()`).
  `is_null` / `is_not_null` are always allowed (an absent optional field reads as null); `expect()`
  reads the raw payload and is not checked; a field whose type a `TypesSwitcher` picks, or one the
  form does not know (a dynamic fieldset's), is skipped.
- **Never pass `$this->ensure()->...` as a fieldset condition**: `ensure()` registers a form-level
  assertion, so the form is rejected instead of the fieldset skipped. Use the fieldset's `->if()`.
- Fieldsets: `fieldset()` (static, populated at definition time) or `dynamicFieldset()` (factory
  called with the validation context).
- **A field whose value has fields is a sub-form** (`SubForm`: `group()`, `repeat()`, `record()`), a
  type beside `TypesSwitcher` and not a Gobl one, so a reader of `Field::getType()` tells three
  apart. Each item is validated by its own `Form` in its own context (`FormValidationContext::child()`),
  so refs inside are relative and rules read the item alone; the path is added on the way out
  (`SubForm::at()`, `AbstractFieldContainer::refusedBy()`). A fieldset is only the form's own fields
  drawn together: it never nests. What walks a form's fields must go inside (`assertRulesFit()`,
  the session's `evaluateForm()`, the API docs' `formSchema()`).
- **`AsyncValue`: a value the server resolves on validation, whose disclosure its constructor
  decides**. `AsyncValue::secret($factory)` never leaves the server and withholds its rule set;
  `AsyncValue::public($factory, $preview)` sends the preview (`{$preview: {value}}`) and the client
  checks the rule itself. The constructor is private so that a secret cannot become public by adding
  an argument: turning one into the other is a visible change of method, and
  `ResumableFormServiceTest::testASecretValueReachesNoResponse` fails on any leak. Previews are
  computed only in `Form::toClientArray()`, which every path sending a form to a client uses (the
  envelope's `form`, the OpenAPI `x-oz-form` `init_form`); `AsyncValue::withPreview()` is internal.
- **A form's version** is `Form::version()` when its author sets one (a generator: its definition's
  hash), else a fingerprint of the whole bundle a client is sent, **previews left out**
  (`AsyncValue::withoutPreview()`), since they vary per user and per moment. The server never checks it
  on resume (unknown refs are dropped and replayed values validated again): it tells a client whether
  a saved draft still fits, and keys the resume cache of a form with neither id nor name.
- **Run `make fix` knowing its `strict_comparison` rule turns `==` into `===`**: where a loose
  comparison is meant (`Rule::same()`), write it so the fixer cannot rewrite it.

### CSRF

A route guard (`CSRFRouteGuard`, `->withCSRF(RequestScope::STATE)`), not a form property. Tokens are
`id.issued_at.mac` (HMAC with the app secret over id, issue time and scope ID), sent in `_csrf` or
`X-XSRF-TOKEN`, valid `OZ_CSRF_TOKEN_LIFETIME` seconds. By default (`OZ_CSRF_SESSION_DEFAULT`), unsafe
requests authenticated by the session cookie need a STATE-scoped token even without `withCSRF()`;
bearer / API-key requests, requests without the session cookie and sub-requests are not checked. Opt
out with `->withoutCSRF()` (webhooks, cross-site posts on purpose); a child can opt back in. Sessions
expose the token in the readable `XSRF-TOKEN` cookie (axios and Angular send it back); pages use the
`csrf_token` template global.

### Discovery

`X-OZONE-Form-Discovery: ?1` makes a route answer its form bundle instead of running its handler
(`FormDiscoveryRouteInterceptor`). The bundle is a **top-level `form` key next to `data`** in the
envelope, not inside it. Its `action` is the **absolute path** of `submitTo()` (`Uri::getAbsolutePath()`:
no scheme, no authority), so an answer is not tied to the host it was asked on, and `null` when the form
declares none. Header booleans are RFC 8941: `Headers::getBool()` reads `?1` and `?0` and
**nothing else** (any other value silently falls back to the default), which holds for every boolean
header (`X-OZONE-Form-Resume`, ...).

A field's type is sent through `Field::frontendType()`, which is **enough for a client to check a value
the way the server will**: an enum adds its `enum_cases`, and a type implementing
`FrontendTypeOptionsInterface` adds the rules it takes from the settings, resolved at discovery (a
password's effective `min` / `max`, a username's `min`, `max` and portable `pattern`, a gender's
`allowed` values). A type whose rules depend on a setting implements it rather than leaving the client
to copy the setting.

A route whose form is declared through a provider (`RouteFormDeclaration::provider()`) **discovers no
form**: that declaration holds neither a form nor a factory, so `resolve()` gives null and the answer
carries no `form` key. Its forms are the provider's steps, read through the resume flow below. Only a
form or a factory declaration is discoverable.

### Resume

- **`init` always opens a new session**, it never picks up one under way: a client that wants to come
  back to a filling keeps the `resume_ref` and reads `state` with it. `next` after the **init step**
  keeps no history, so a `back` there answers `OZ_FORM_SESSION_NO_HISTORY`: history starts once a
  step of the STEPS phase was submitted.
- **`Form::resumable()`** (opt-in per form; route-level `->resumable()` does not enable it): a failed
  attempt saves what validated before the failure, the next attempt replays it
  (`Field::revalidateStored()`), and the entry is cleared through `onSuccess()`. Entries (store
  `oz:form:resume`) are keyed by form identity (id, else name, else version — **set an id**), the
  `Route::key()` partition and the resume scope. A replayed value that no longer validates is dropped.
- **Resumable form sessions** (`Forms\Resume\`): multi-step, server-side sessions driven by a provider
  (`ResumableFormProviderInterface`, registered by name in `oz.forms.providers`) through the
  `FormSessionManager` state machine (INIT -> STEPS -> DONE). Driven either by the standalone
  endpoints (`/form/:provider/init|next|back|cancel|evaluate|state`; the `resume_ref` travels in
  `X-OZONE-Form-Resume-Ref`), which **reject providers with `requiresRealContext()`** (the default),
  or on the route itself (`->form(MyProvider::class)` or `->resumable()`, with
  `X-OZONE-Form-Resume: ?1` and `X-OZONE-Form-Resume-Action`), where the route's auth, guards and
  middlewares apply. The completed session is consumed by submitting the route with its ref, or by
  `FormSessionStore::requireCompletion()`.
- **Binding** (`FormSession::assertUsableBy()`): a session is usable only by its provider, a
  route-bound one only on its route, and an unbound session of a provider requiring real context is
  never trusted.

---

## 8. Authentication, Authorization and Request Security

Methods (`oz.auth.methods`, per router in `OZ_AUTH_API_AUTH_METHODS` / `OZ_AUTH_WEB_AUTH_METHODS`,
per route with `withAuthentication()`): `SESSION` (cookie, always satisfied, stateful), `BEARER` and
`API_KEY_HEADER` (resolve an `OZAuth`), `BASIC`, `DIGEST`. The active one is `$context->auth()`;
guards store results for `$ri->getGuardStoredResults(GuardClass::class)`.

**OZAuth** providers drive multi-step authorizations (email / phone ownership, account recovery, file
access): `Auth::provider($context, $auth)` rebuilds one with the row's reference;
`AuthorizationService` exposes `/auth/:ref/authorize|refresh|state|cancel`;
`->withAuthorization('auth:provider:...')` guards a route with one.

**`tnet` answers named sections** beside its own fields (`oz.tnet.sections`, a name to a
`TNetSectionInterface`; `null` removes one), all of them or those `?sections=a,b` names, under
`sections`, with `Cache-Control: no-store`. A section that needs a signed-in user is not built for
nobody, and one that throws is left out and logged: the heartbeat never fails for a section. OZone
registers `reader` (`Auth\TNet\ReaderSection`): the identity type and id, the roles **as the request
decides with them** (none under a scoped auth, where a role grants nothing), and the weights of the
project's role enum -- which makes the hierarchy visible to a signed-in user, by the owner's choice;
a project for which it must not be replaces the section.

- **A content security policy is declared as directives and never as the header string**
  (`OZ_CONTENT_SECURITY_POLICY`, `Http\ContentSecurityPolicy`): a settings map merges key by key,
  so a scope tightens one directive and keeps the rest, where a string can only be restated whole.
  It **ships empty on purpose** -- which origins a page may load is a fact about a project, and a
  policy that breaks a working page is one a project switches off rather than tightens -- and
  `ContentSecurityPolicy::STRICT` is the one-line opt-in. What a page needs beyond the project's
  policy is granted with `with()`, which starts from the directive that answers today, so a grant
  cannot end up narrowing the page it was granted to. The API doc view is exempt by setting
  (`OZ_API_DOC_CSP`), being the one page here that third-party code renders.

- **A secret is checked only while the authorization is `PENDING`**: once refused (tries used up) or
  granted, `authorize()` refuses without looking at the secret, so the try limit holds. Only
  `refresh()` (new code, tries reset) reopens one. `getState()` throws `OZ_AUTH_HAS_EXPIRED` past
  `expire_at`: the row outlives its expiry until the garbage collection, and grants nothing then.

- An authorization carries a **label shown to the user**: set it on the scope
  (`AuthorizationScope::setLabel()`), otherwise `generate()` names it after the provider, since the
  column requires one.
- **What a client is told**: opening one answers `{auth_ref, auth_refresh_key}` (`generate()` puts
  them there), plus what the provider adds: `first` for a message just sent, `two_fa_required` and
  `channel` for a 2FA challenge. A provider **adds** its keys with `setDataKey()`; `setData()` would
  drop the reference and leave the client with nothing to answer. The token travels only in the
  message, as the link `GET /auth/link/:ref/:token`. Starting a verification again opens a new
  authorization rather than refreshing the one open.
- **What must be proven before an account exists or is handed back** is configurable per user type in
  `oz.auth.verification`: a map of user type to accepted provider names, `*` being the fallback.
  An **empty list** means nothing is proven (the identifier is taken as given, verified later), and a
  project's own provider is named here. `VerificationPolicy` reads it; `/signup` and
  `/account-recovery` guard their door only when every type requires something, and the handler always
  enforces the rule of the type it was given, since the type is a form field a guard cannot see:
  `VerificationPolicy::resolve()` runs the guard's check itself when the route did not. Once the
  action is done, `VerificationPolicy::consume()` deletes the authorization, so it serves once.
- **An ownership verification says what it is for** (`VerificationPurpose`: `check`, `sign-up`,
  `account-recovery`), given to `/auth/verify/email|phone` as `purpose`, with `auth_user_type` for the
  account a recovery is for. The owner is told it before confirming, every text being the purpose's
  own lang key (`VerificationPurpose::text()`), and `resolve()` refuses a verification started for
  another purpose or user type (`OZ_AUTH_WRONG_PURPOSE`). **A recovery link sets the new password on
  its own page** (`AuthLinkView`, `oz.auth.link.recovery.blate`), then `redeem()`s the authorization:
  whoever started the recovery is granted nothing by the owner opening the link, and recovers only
  with the code. A provider built directly (not through `/auth/verify/*`) must pass the purpose it is
  for: `OwnershipVerificationProvider`'s constructor takes it, and `fromForm()` reads it from a form.
  Each purpose has its own lifetime (`OZ_AUTH_VERIFICATION_LIFETIMES`), and the link's GET refuses an
  authorization that is not `PENDING`, so a dead link never shows a button or a form that could only
  fail. **A verification is tied to no session**: its row holds no state ID, `GET /auth/:ref/state` is
  open to whoever holds the reference, and the link page needs no session either -- a client keeps
  `auth_ref` outside the session (in the browser's storage, say) and comes back to the flow after a
  reload. Only 2FA is session-bound, deliberately.
- **Two-factor authentication** (`Auth2FA`, booted by default): a user with `2fa.enabled` in their data
  store has their login interrupted, the user is detached, an authorization is opened through
  `TwoFactorAuthorizationProvider` on the channel `oz.auth.2fa` selects (`totp`, `email`, `sms`), and
  `OZ_2FA_REQUIRED` carries the reference. The client answers `POST /auth/:ref/authorize` with the
  code; the provider re-attaches the user and the login goes through. The code is answered **only by
  the session that signed in**: `authorize()` compares the state ID before checking it, so a foreign
  request is refused (`OZ_2FA_SESSION_MISMATCH`) without spending the challenge.

- **Passwords** are checked through `AuthUsers::checkPassword()` only: failures are counted per
  account (or per submitted identifier when unknown) by `LoginThrottle`, unknown accounts are checked
  against a dummy hash, and clients get one generic `OZ_AUTH_INVALID_CREDENTIALS`. `POST /login` is
  also rate-limited per IP. `DigestAuth` counts its failures in the same throttle (per auth key); its
  nonces are HMAC-signed, expire (`stale=true` challenge) and are single-use (per increasing `nc`),
  tracked in `oz:auth:digest:nonces`. An authenticator app's code is single-use too:
  `TotpChannel::useCode()` takes it (`oz:auth:2fa:codes`), where `TOTP::verify()` only checks it.
- **Never put passwords, tokens or raw payloads in exception data**: exceptions are logged, and
  `ErrorUtils::redactSensitiveData()` is only a safety net.
- **Never authorize or change state on a GET.** Auth links (`GET /auth/link/:ref/:token`) only render a
  confirmation page (or a recovery form) whose POST consumes the token, so mail scanners and previews
  cannot. Web logout
  (`GET /logout`) needs `_csrf`.
- **Redirect targets**: every redirection is checked against `OZ_REDIRECT_ALLOWED_HOSTS`
  (`RedirectPolicy`, read by `Navigator::redirect()`), which allows the current host and the hosts it
  lists, or any host with `'*'`. The one exception is `redirectRoute()` to a route declaring a host:
  that host is built from the route's own template, declared in code, so it needs no entry. A route asking a client for a destination validates the field too,
  with `TypeUrl::allowAbsolutePath()->allowedHosts(RedirectPolicy::fromContext($ctx)->hosts())`, so
  the field and the redirection cannot disagree; never build that host list by hand.
- **Client IP: always `Context::getUserIP()`.** Forwarding headers are ignored unless the TCP peer is
  in `oz.proxies`; then `OZ_CLIENT_IP_HEADER` (e.g. `CF-Connecting-IP`) or else the right-most
  untrusted hop of `Forwarded` / `X-Forwarded-For`. Scope IDs never include the port. Behind a
  trusted proxy only, host and scheme (then port) come from `Forwarded` / `X-Forwarded-Host` /
  `X-Forwarded-Proto` / `X-Forwarded-Port`, so URLs, links and the cookie `Secure` flag follow what the
  client used (`OZ_COOKIE_SECURE` can force it).
- CORS (`OZ_CORS_ALLOWED_ORIGIN`, `Http\CorsPolicy`): `'self'` by default, an origin, a list, or `'*'`
  without credentials. Disallowed origins are rejected at `RequestHook`
  (`OZ_CROSS_SITE_REQUEST_NOT_ALLOWED`): a front end served from another origin (a dev server, a
  separate app host) is added here.
- **Cookies are host-only by default** (`OZ_COOKIE_DOMAIN` = `self`: no `Domain` attribute). Naming a
  domain sends the cookie, the session included, to every subdomain of it (RFC 6265), and naming the
  request host breaks behind a proxy that rewrites `Host`, where the browser refuses a cookie for a host
  it never saw. Set a domain only to share cookies across subdomains, on purpose.

Sessions (`Sessions\Session`, table `oz_sessions`) are a boot receiver. They start lazily: an
anonymous request gets no session row and no cookie. A new session is kept only once used — its ID
handed out (`Session::id()`: CSRF token, rate-limit key, form-resume scope), a user attached, or its
store data changed — so never write per-request noise into the auth store. Until then it has no
`OZSession` entity and no ID, so an anonymous request does not touch the database at all. Framework code adds cookies
to a response with `Cookies::applyTo()`, never `withHeader('Set-Cookie', ...)`, which would drop the
handler's own; `$context->requireAuthStore()`
is the stateful store. Force a logout everywhere with
`AuthUsers::forceUserLogoutOnAllActiveSessions($user)`.

**Identity** (DESIGN LAW 1): a user type is a key of `oz.auth.users.repositories` mapped to an
`AuthUsersRepositoryInterface` (`AuthUsersRepository::DEFAULT_AUTH_USER_TYPE` is `user`, served by `oz_users`,
which `OZ_AUTH_USER_DEFAULT_TABLE = false` leaves out), and a request names the type it means
(`auth_user_type`). Where nothing names one, the type is `AuthUsersRepository::defaultType()`
(`OZ_AUTH_USER_DEFAULT_TYPE`), never the constant. An account is found by its id
(`getAuthUserByIdentifier()`) or by an identifier **type and value**
(`getAuthUserByIdentifierType()`), both strings a repository reads as it likes;
`AuthUsers::identify()` / `identifyBySelector()` route to the repository of the type and validate
nothing about the kind. An entity answers what it has through `getAuthIdentifiers()` (a free map,
`['id' => ..., 'email' => ...]`), carries per-user state in `AuthUserDataStore`
(`getAuthUserDataStore()` / `setAuthUserDataStore()`, persisted in the entity's data column), and says
whether it may sign in through `isAuthUserValid()` -- which means **enabled**, not verified, and is
the project's to interpret. A flow that needs to reach a user reads the address from
`getAuthIdentifiers()` and throws when it is absent (`TwoFactorAuthorizationProvider::sendEmail()` /
`sendSms()`), rather than assuming a column; an ownership verification is handed the identifier by the
request instead, and finds the account by identifier type
(`AuthUsers::identifyBySelector()`), so it assumes no column either.

- **A session is bound to the source it was opened from**: `SessionAuth` stores a key for it
  (`OZ_SESSION_SOURCE_KEY`: a User-Agent hash by default, or the client IP) and `Session::start()`
  compares the loaded row's stored key with the current request's (`Session::sourceChanged()`, from the
  `request_source_key` column; `sourceKey()` is the request's own key, not the stored one). Where
  `OZ_SESSION_HIJACKING_FORCE_SAME_SOURCE` is on, a session carrying a user is then refused (403
  `OZ_SESSION_HIJACKING_DETECTED`, after `SessionHijackingDetected`, which carries the user, the
  session ID and both source keys, never the session) and one carrying none is restarted. The refusal drops the session
  and CSRF cookies (`Session::abandon()`, on `ResponseHook`) and leaves the stored session alone: the
  client is not stuck sending an ID every route refuses, and a client replaying the cookie of a
  session it cannot use does not sign its owner out by sending it.
  The check runs once, when the session starts: the source of a request cannot change while it is served.

**Garbage collection** (`App\GarbageCollector`): modules register collectors from `boot()`
(`GarbageCollector::register()`; built in: `oz:sessions`, `oz:auths`, `oz:temp-fs`, `oz:cache`). They run
from the hourly `oz:gc` cron task and, only while no scheduler runs cron (none for an hour:
`CronRunner::isScheduled()`; requests running the due tasks do not count), after the response on 1
request in `OZ_GC_PROBABILITY`; a failing collector is logged and does not stop the others.

---

## 9. Database & ORM

ORM: [Gobl](https://github.com/silassare/gobl) — read `vendor/silassare/gobl/.github/copilot-instructions.md`
before using it. `App\Db` (final, static) holds the instance (`db()`).

`Db::init()` runs lazily (section 2). Its order: column type provider; migration state checked (the schema matching the installed
version is loaded, see section 14); `DbSchemaCollectHook` (plugins add tables); project schema
(`oz.db.schema`); `DbSchemaReadyHook`; ORM classes enabled for the OZone and project namespaces;
`db()->lock()`; `DbReadyHook`, on which the CRUD listeners and entity collections register once,
gated on the recorded migration version (a settings read, never a query).

The installed migration's schema is loaded lazily (`Db::new()` calls Gobl's `setLazySchema()`): each
table is built when first used -- asked for, listed, or reached through a relation or foreign key -- so
a request pays for the tables it touches; `getTables()` builds them all.

- OZone's schema is `oz/oz_default/oz_schema.php`; its entities (`OZONE\Core\Db`) and the project's
  (`{OZ_PROJECT_NAMESPACE}\Db`) are generated by `oz db build`.
- **Always bound a query**: `$qb->find(ORMOptions::makePaginated($max, $page))`; `find()` with no
  options returns every row. Cursor pagination: `ORMOptions::makeCursorBased()` then
  `getItemsWithCursorMeta()`. `RESTFulAPIRequest` extends `ORMOptions` and passes as-is.
- `App\Keys`: `salt()` / `secret()` (from `.env`), session IDs, auth tokens and codes, `id32()` /
  `id64()` refs.
- `Crypt\SignedSerializer` prepends and verifies an HMAC, so only what the app wrote is ever
  unserialized; `DbStore` and `FileStore` store through it (an unsigned entry reads as a miss).

---

## 10. Column Types and Files

Custom column types extend `Gobl\DBAL\Types\Type`, registered in `oz.db.columns.types`: `TypePhone`
(E.164 without spaces), `TypeEmail`, `TypeUrl`, `TypeUsername`, `TypePassword` (hashed in `phpToDb()`
unless already a hash), `TypeCC2`, `TypeGender`, `TypeFile`, `TypeColor` (lower case, optional
`alpha` and `palette`, a color of which may carry a label), `TypeDuration` (whole seconds; its `units` are what a control offers, never a
rule), `TypeDateRange` (`{start, end}` as timestamps, stored as JSON). `registered()` /
`notRegistered()` / `authorized()` restrict to known values. A type's options are described in
`schemas/column-types.schema.json`, which `ColumnTypesSchemaTest` holds to the classes.

- **A date column answers the Unix timestamp it stores**, which is Gobl's default: `timestamps()`
  and `timestamp()` need no format, and the code comparing one of these columns as a number is
  reading a number. A column that wants a string says so where it is declared
  (`->format(DATE_ATOM)`, or any `date()` format, as `TypeUtils::birthDate()` does with `'Y-m-d'`).
- **A `->temp()` file column holds a TempFS `{ref}/{name}` reference, never a path.**
  `ValidatedFile::getPath()` resolves it through `TempFS::path()` at each call, so it follows the
  project directory across instances. Build one with `ValidatedFile::forTempFile()`, read a stored
  value with `forTempValue()`, check it with `isAvailable()` (ref not expired **and** file present),
  never `is_file(getPath())`. `TempFS` rejects a ref or name that is not a single safe path segment.
- **Uploading** (`FS\Services\UploadFiles`, registered by default in `oz.routes.api`): `POST /upload`
  takes the files of one request and wants a signed-in user; a big file goes through
  `POST /upload/chunk/start` (`name`, `size`, `type`, answering a `ref`) then
  `POST /upload/chunk/add` (`ref`, `chunk_index`, `chunk`), and the chunk that completes the declared
  size answers the assembled file. A chunk is at most `CHUNK_MAX_SIZE` (1 MB, the form refuses a bigger
  one) and sending the same index twice is ignored, so a client may retry one. **What was received
  lives in the session** (`requireAuthStore()`), so every chunk comes from the client that started the
  upload, with its CSRF token; `DELETE /upload/chunk/{ref}` drops it. The stored name is never the one
  that was sent: `FS::sanitizeFilename()` slugifies it, adds a random suffix and takes the extension
  from the type.
- **An auth user's picture is never reached by a file key**: `oz:auth-user-picture`
  (`Auth\Views\AuthUserPictureView`, `/auth-users/{type}/{id}/picture`) serves the picture of any
  auth user type whose entity is an `AuthUserPictureInterface` (every `makeAuthUserTable()` table, its
  `pic`) to whom `OZ_AUTH_USER_PICTURE_ACCESS` allows, "self" being the same type **and** id
  (`AuthUsers::same()`), through `FileFilters` like `oz:files` and never as its original; an image
  that is no `OZFile` (its fallback, a rendition rendered again) goes through
  `ImageFileFilterHandler::render()`, never a second pipeline. A type no repository serves, or an id
  no auth user of it has, answers as a refusal, so 404 is only ever said to a viewer the rule allows.
- **Virus scan** (`FS\Scan\FileScan`, `oz.files.scan`, off by default): every new `OZFile` goes
  through it from `FileEntityTrait::save()`, clones excepted. `sync` scans before the insert and throws
  `FileScanRejectedException` after deleting the content; `async` inserts `pending` and queues a
  `FileScanWorker`. The verdict (`file_scan_state`) is saved on every record sharing the content, and
  `GetFilesView` refuses what `FileScan::isServable()` rejects.
- **Object storage never holds a whole object in memory** (`FS\S3\`). `S3Client` streams through
  `CurlTransport` when `ext-curl` is loaded, else `StreamWrapperTransport`, which cannot stream a
  request body and so uploads in `OZ_MINIO_PART_SIZE` parts. Use `putObjectFromStream()` /
  `getObjectTo()` for anything not known to be small. The payload hash comes from reading a seekable
  body once; `UNSIGNED-PAYLOAD` only for a body that cannot be read twice.

---

## 11. CRUD

`CRUD\TableCRUDListener` subclasses (registered in `oz.gobl.crud`) wrap Gobl ORM events with access
control through `allow(): AllowRuleBuilder` (`ifRole()`, `ifRoles()`, `when()`, `onlyIfIs()`). By
default create is allowed and delete, delete-all, update-all and **create-bulk** (several rows the
caller gives, gobl's `CREATE_BULK`) are denied; a `BaseHandler` allows create-bulk to administrators
unless it sets its own rule. A table's actions, and their right names (`{morph type}.{action}`), are
one list read off gobl's `ActionType`: `CRUD\TableActions`. Several rows of one table created
through relations in one request are a bulk create of that table.

**Rights**: a role is given or refused rights (`oz_role_rights`, `Access\RoleRights`); an auth
user's rights are their roles' joined, then their own over them, a super admin starting from `*`
(every action) -- `AccessRights::of()`, the one place they are computed, read through
`auth()->getAccessRights()` by every guard and CRUD check. A role holds what it was given, nothing of
lighter roles'; only a super admin changes a role's rights. `withRole()` is the exact role: use
`withRoles(RoleStrategy::GTE, [$role])` for "this role or heavier" (`or_at_least:` for a role that passes whatever the list).

`register()` runs once per process and takes no context: a listener reads the request being handled
when an event fires, with `$this->context()` (`Context::current()`) — never one kept from
registration, which under a worker is the boot context, with no user.

Listeners attach on `DbReadyHook`. When the database initializes because a request loads its first
generated ORM class (`Db::initOnFirstUse()`), that hook waits until the class is complete
(`ClassLoader::afterLoad()`): PHP cannot load a class that is still loading, so a listener may use the
generated classes (`XxxCrud::new()`, `XxxEntity::crud()`, their constants). `TableCRUD::events('<table>')`
(a Gobl `CRUDEventProducer`) listens by name, loading none; `BaseHandler` uses it with its table.

---

## 12. Hooks & Events

`Hooks\Hook` extends `PHPUtils\Events\Event` and carries the `Context`; `::listen()` takes a priority
(`Event::RUN_FIRST`, `RUN_LAST`, or a number). **Register listeners from `boot()` only** — once per
process; a second `bootstrap()` does not re-notify the boot receivers, whose `boot()` methods are not
individually idempotent.

| Event                                                       | When                                                                       |
| ----------------------------------------------------------- | -------------------------------------------------------------------------- |
| `InitHook`                                                  | end of bootstrap, database available                                       |
| `RequestHook`                                               | before each request, sub-requests included (origins rejected here)         |
| `ResponseHook`                                              | before the response is sent (CORS, `OZ_SECURITY_HEADERS` and the CSP here) |
| `FinishHook`                                                | after the response was sent, whichever way; not for sub-requests or calls  |
| `EndRequestHook`                                            | a request's state is released (`OZone::endRequest()`): per-request cleanup |
| `RedirectHook`                                              | before a redirect (`Uri $to`)                                              |
| `DbSchemaCollectHook` / `DbSchemaReadyHook` / `DbReadyHook` | see `Db::init()`                                                           |

Other families: migrations (`MigrationBeforeRun`, `MigrationAfterRun`, `MigrationCreated`), router
(`RouteNotFound`, `RouteMethodNotAllowed`, `RouteBeforeRun`, `RouterCreated`), auth
(`AuthUserLoggedIn`, `AuthUserLoggedOut`, `AuthUserLogInFailed`, `AuthUserUnknown`), cron
(`CronCollect`), queue (`JobBeforeStart`, `BatchFinished`).

---

## 13. Plugins and Scopes

Plugins (`Plugins\AbstractPlugin`, enabled in `oz.plugins`, booted by `OZone::bootstrap()`) add their
source settings in `boot()` with `Settings::addSource($this->getScope()->getSettingsDir()->getRoot())`;
the stateful settings directory is registered by `AbstractScope`. A plugin's state is under
`data/{kind}/plugins/{name}/`, and its public files inside the application's pool
(`data/root/static/plugins/{name}/`) so one symlink exposes them. `Plugins::ozone()` is the core plugin.
A plugin's **requirements are its package's Composer `require`**, among the packages of the plugins
`oz.plugins` lists: `Plugins::bootOrder()` boots them first, and refuses by name a required plugin
left disabled and a cycle. Never add a second list of what a plugin requires: Composer's is the one.
A plugin **names what it ships** -- `getSettingsSource()` and a schema file (`getSchemaFile()`, the
shape of `oz_schema.php`) -- and `AbstractPlugin::boot()` adds them, so `oz plugins describe` reads
them without booting it; prefer naming them to adding them from code. A plugin that defines a kind
of file other plugins ship says what the described one ships by listening to `PluginDescribeHook`.
What only a plugin can check goes into `oz doctor check` through `DoctorCheckHook`, never a command
of its own that a deploy would have to know to run.
**A package names the plugin it ships in an `ozone.json` beside its `composer.json`**, which says
only `"extra": { "ozone": true }` (`plugin`, and an optional `afterCreate`, an `oz` command line;
the format is `schemas/ozone.schema.json`, and the reader and the schema are tested to agree), read
by `Plugins\PluginPackage` without loading the package: `oz plugins add` and
`oz project create --require` enable it and run the step in a new process inside the project, since
only there is the plugin loaded. Never a second list of a package's plugin elsewhere.
**Seeders** (`oz.seeders`, `oz db seed [--demo]`) write what is missing and never update a row: use
`Seeders::insertMissing()`, keyed by a stable value, so a re-run on every deploy keeps every edit.
**Resources edited in production with history** go through `Revisions::of($namespace)`: append-only
rows in `oz_revisions`, null for a removal, a write based on the revision its author read and refused
when stale. Never update or delete a revision row, and never keep a second history table beside it.

A **scope** is an entry point (`api`, `www`, ...): `scopes/{name}/` (settings and templates overrides,
denied to the web), `public/{name}/` (`index.php`, the `static` symlink) and `data/{kind}/{name}/`.
`OZone::bootstrap()` registers the served scope's stateful settings first, so they are a source before
any group loads (the last source, so they win); building another scope (`app()->getScope('x')`)
registers nothing. An `api` scope loads `oz.routes.api`, others `oz.routes.web`. `oz project create`
makes an `api` scope; `oz scopes add` adds more. **A scope's kind is recorded in
`scopes/{name}/scope.json`** (`Scopes\ScopeKind`), which `oz scopes add` writes and `oz project link`
backfills from the entry point: what needs the kind of a scope it does not serve (its build, a call
into it) reads the record, never the entry point's source.

**A route of any scope can be called as nobody, in process** (`Context::callAnonymously()`): a GET by
route name, a new root context from `127.0.0.1` with nothing of the caller's (no session, no
identity, no body), answered as a visitor would be and unsent; no session written, no `FinishHook`,
no `EndRequestHook`, and the caller goes on whatever the runtime. It is refused inside an open
transaction, the same call inside itself is a cycle, and the rest is bounded by
`OZ_ANONYMOUS_CALL_MAX_DEPTH`. Another scope runs under `OZone::inScope()` (`@internal`), which
swaps, and puts back in `finally`, what is the scope's: what `scope()` answers, its asset sources,
its routers (and in production its own route table) and its settings layer. Each owner keeps its own
statics behind an `@internal` enter / leave pair; layers are built once and kept, so a warm switch is
array moves. Process-wide wiring is never swapped -- the database, plugins, listeners, class loader,
runtime, logs, proxies -- so a scope declaring `oz.boot`, `oz.plugins`, `oz.db*`, `oz.gobl.crud`,
`oz.stores*` or `oz.logs` otherwise than the served one is refused, naming the group. Entering a
scope also makes the project namespace read `scopes/{name}/`, for good (PHP unloads no class;
`oz doctor check` warns of a class two scopes declare). **Never read another scope's settings files
by hand**: read them through `OZone::inScope($scope, $fn, true)`, the settings-only switch, which
merges them as that scope does and compares nothing, since a read wires nothing
(`DeployInitializer::serverName()`); nothing but a read may run inside it. A static derived from
settings that is not one of those swapped serves the served scope's value inside a call.

**`/robots.txt` is a route of every scope** (`Web\RobotsTxt`, `oz:robots`), never a file: its text
comes from the `RobotsTxtProviderInterface` that `OZ_ROBOTS_TXT_PROVIDER` (`oz.request`, a scope may
name its own) names, given the request so it answers per scope and host; the default keeps every
crawler out. Every server configuration OZone generates (`.htaccess`, nginx, `oz/server.php`) sends the
path to `index.php` **even where a file of that name exists**, so no leftover file shadows a provider.
An older scope's `public/{name}/robots.txt` and `.htaccess` exemption are reported by `oz doctor check`
and never removed for the project: without the file, a server still exempting the path answers 404,
which a crawler reads as everything allowed.

---

## 14. Migrations

`Migrations::getSourceCodeDbVersion()` is the latest migration **file**'s version;
`getInstalledDbVersion()` reads `OZ_MIGRATION_VERSION` (`oz.db.migrations`), the version the
**database** is at — written when a migration runs, and what `Db::init()` uses to load the matching
schema before any connection exists. `getState()` compares the two, so a created-but-unrun migration
is `PENDING`; `hasPendingMigrations()` is also true for a database not installed yet. Migration files
(`{project}/migrations/`) return a `MigrationInterface` generated by Gobl's diff, with unique versions.

`oz migrations check | create --label=... | run [--skip-backup] | rollback --to-version=N` — `run`
backs the database up first unless told not to, and so does `rollback`.

---

## 15. Job Queue

`Queue::get(name)->push(new MyWorker(...))->dispatch()`. A `Job` is a value object; `JobContract` binds
it to a store (`DbJobStore`, or `RedisJobStore` via `oz.redis`); workers implement `WorkerInterface`
and are registered with `JobsManager::registerWorker()`.

```
PENDING -> RUNNING -> DONE
                   -> FAILED -> PENDING (retries left; run_after = now + retry_delay)
                             -> DEAD_LETTER (retries exhausted)
CANCELLED (terminal)
```

- **A run takes one job at a time** from `JobStoreInterface::claimable()`, most urgent first and by
  arrival among equals, each re-read as it is reached; a pass hands out no more than were pending
  when it began. `iterator()` reads a queue, it does not run one. A job that has run is no longer
  pending, so a list of pending jobs read ahead is a list of rows that have moved.
- `lock()` is atomic (`UPDATE ... WHERE locked = false`); stores skip jobs whose `run_after` is ahead.
  A lock that fails means another worker was first, which `run()` passes over rather than counting.
- **Async workers** (`isAsync()`): `runJob()` locks, sets RUNNING and spawns
  `oz jobs run --store=X --job=<ref> --force` (with `Process::php()`: this may be a request's
  process) **without releasing the lock** — the subprocess owns it
  and releases it through `finish()`. If spawning throws, `runJob()`'s catch finishes (and unlocks)
  exactly once.
- `Queue::setMaxConcurrent()` demotes async workers to synchronous runs above the limit. Chained jobs
  (`Job::setChain()`) use default retry settings.
- **Batches** (`BatchManager::create()`): each job holds the integer `oz_job_batches.id`;
  `BatchFinished` fires once when every job is terminal, dispatched from `JobsManager::finish()`
  through the owning store's `countByBatch()` — never by querying `oz_jobs` directly.

### Messaging

`Messaging\Messenger` sends every message (`Message`, `MailMessage`, `SMSMessage`, `NotificationMessage`),
OZone's own verification and two-factor messages included, on the channels of `oz.messaging`.

- **Recorded before anything is attempted** (`oz_messages`), one record per recipient; a message is
  never dropped silently: skipped ones carry their reason and are logged.
- Queued messages are `MessageWorker` jobs on `OZ_MESSAGING_QUEUE`, payload **encrypted** (template data
  holds codes and links), run after the response (a `FinishHook` listener, request-scoped refs in
  `CacheRegistry::runtime()`) and by the `oz:messages` cron task, which runs the retries. A cron task runs
  once per minute: a retry may wait for the next one. **Never put template data in `oz_messages`.**
- A transport only delivers (`TransportInterface`): retries, records and the decision to send are the
  Messenger's. `LogTransport` is the default and is unavailable in production on purpose.
- Old records go with the `oz:messages` garbage collector; a record sent `once()` is the only memory of
  that send, hence its own retention (`OZ_MESSAGING_ONCE_RETENTION`, null by default).
- **A message is drawn in its scope** (`Message::scope()`, else `OZ_MESSAGING_SCOPE`, else the sender's),
  resolved at send and carried in the job: `render()` runs inside `OZone::inScope()`, and templates
  build links with `Context::atScopeOrigin()`, never the request's context -- a worker's request is
  a mock of `http://localhost`, an API request is not where the site's reader goes.
- **A scope may be served at a path of its origin** (`example.com/api`): a request served there
  reads its base path off `SCRIPT_NAME`; what is built with no such request (`atScopeOrigin()`,
  `oz deploy init`) reads `oz.request.OZ_SCOPE_PATH` (`Context::scopePath()`), set by
  `oz scopes add --path`. `oz deploy init` writes one vhost per host: a scope alone at its host's
  root as before, scopes sharing a host each mounted at its path, handed its own entry point with
  `SCRIPT_NAME` at that path.
  `oz project serve` does the same for PHP's built-in server: it writes a routing table
  (`server.routes.json` in the cache dir, named by `OZ_SERVER_ROUTES`) that `oz/server.php` reads,
  so the scope at a path gets `SCRIPT_NAME` at that path, and a scope's files come from its own
  public directory. `--all` serves every scope in one server, chosen by its origin's host and its
  path.

---

## 16. Cron

`CronCollect::listen(fn () => Cron::call($callable, 'name')->everyHour())` (also `Cron::command()`,
`Cron::work()`); these return the `Schedule`, so task options (`inBackground()`, `oneAtATime()`,
`setTimeout()`) need `Cron::addTask()` + `$task->schedule()`. A task without a schedule runs every
minute; with several, any due one fires it. Window predicates (`between()`, `notBetween()`,
`timezone()`) are evaluated lazily at `shouldRun()`.

- A tick (`CronRunner::tick()`) dispatches due tasks as `CronTaskWorker` jobs to `cron:sync` /
  `cron:async`, then runs both queues. **`CronTaskWorker` calls `Cron::collect()` in its constructor**
  (idempotent), because an async task runs in a subprocess that has not collected the tasks.
- **What runs the ticks** (`OZ_CRON_RUNNER`, `oz.cron`): a scheduler -- `oz cron run` every minute
  (crontab, a systemd timer, a host's cron panel) or `oz cron work`, a long-running process; the
  `oz:cron` route (`/oz-cron`, `CronEndpoint`, mapped only with `OZ_CRON_WEB_KEY`, the key in a header
  or the body, never the URL) for an external service; and, by default (`auto`) while no scheduler has checked in for
  `OZ_CRON_SCHEDULER_TIMEOUT` seconds, the requests: the first request of a minute on a server runs a
  tick once its response is sent (`CronRunner`, a `FinishHook` listener; the other requests of the
  minute read one small file, `.ozone/cache/cron.minute`). Ticks from requests and the route run the
  background tasks in-process (no subprocess from a web process).
- **A task runs once per scheduled minute, whoever ticks**: its job's ref is the task's and the minute's
  (`Cron::jobRef()`) and a job store refuses a ref it has (`JobStoreInterface::add()`), so two servers'
  schedulers, requests and the route never run it twice. A tick also dispatches the minutes no tick ran,
  an hour back at most (`Cron::CATCH_UP`), each task once.
- Every tick checks in (the `oz:cron` state store, shared by the servers): `CronRunner::lastTick()`,
  `lastSchedulerTick()`, `isScheduled()`; `oz doctor check` reports it.
- **`oneAtATime()`** is enforced twice through the shared `oz_jobs` table — at dispatch (a PENDING or
  RUNNING job of the task skips it) and at execution (another RUNNING one marks this one done,
  `skipped: true`) — so it holds across servers sharing the database.
- `skipIfLate()` only looks 24 hours back: no effect on monthly or yearly schedules.
- `CallableTask::$callable` has no PHP type (`callable` is not a valid property type): use a
  `@var callable(JSONResult):void` docblock.

---

## 17. Cache and State Stores

**Pick by what losing an entry costs.** Losing a cache entry costs a recomputation; losing a state
entry is visible to a user (a half-finished wizard, a reset rate limit, a re-opened replay window). The
call site says which by the registry it asks; both return a `KeyValueStore`.

|                | Cache                                    | State                                                                                     |
| -------------- | ---------------------------------------- | ----------------------------------------------------------------------------------------- |
| Read with      | `CacheRegistry::store()`                 | `StateRegistry::store()`                                                                  |
| Declared in    | `oz.stores.cache`                        | `oz.stores.state`                                                                         |
| Driver must be | anything                                 | `StoreCapabilities::$durable`                                                             |
| Shipped        | none (image filter renditions are files) | `oz:form:sessions`, `oz:form:resume`, `oz:rate_limit`, `oz:auth:digest:nonces`, `oz:auth:2fa:codes`, `oz:cron` |

- The boundary is enforced both ways: `StateRegistry` refuses an undeclared store and a non-durable
  driver; `CacheRegistry::store()` throws on a state store name (instead of quietly handing out a
  second provider).
- **`durable` is not `persistent`**: `persistent` is "survives the process", `durable` is "losing it
  is not allowed", which depends on where the instance writes. `DbStore` and `RedisStore` are durable;
  `MemoryStore` and `MemcachedStore` never; `FileStore` only with `options: {'root' => FileStore::ROOT_STATE}`
  (files in `data/{scope}/state`, not `.ozone/cache/`).
- Obtain stores from the registries, never by constructing a driver: `store(name)`, or
  `CacheRegistry::runtime(__METHOD__)` (per-request memoization) and `persistent(self::class)`.
- Expiry listeners (`StoreEntryExpiryListenerInterface`, the `expiry_listener` of a store) are called
  by `StoresGarbageCollector`, which scans both groups on drivers with `expiryCallbacks` (`DbStore`) and
  deletes each entry even if its listener throws.
- **A store written from two sides needs a version, and the version is the clock.** Every entry
  carries the microsecond it was written (`StoreEntry::$version`, `StoreEntry::nextVersion()`), which
  is at once the token a conditional write compares (`setIf()`, `deleteIf()`: "write only if it is
  still what I read", one statement in `DbStore`) and the cursor a client reads changes from
  (`changedSince()`). One fact, one column, nothing to keep in step -- and no sequence allocated
  apart from the write it belongs to, which a reader can slip between and so miss a change for good.
  Two writes to **one** key cannot share a version (the second reads what the first wrote, and a
  store read costs far more than a microsecond); two keys can, so a client asks from slightly before
  its cursor and takes a repeat, which costs nothing.
- **Only a store that says `changes` keeps removals.** `changedSince()` has to report a key that is
  gone, or a device keeps it forever; so a store configured `'changes' => true` soft-deletes instead
  of deleting, and `clear()` marks every key rather than dropping the rows. A cache has no use for
  those rows, so it is off by default, and `pruneRemoved()` forgets removals older than a boundary
  the caller picks (`DbStore::CHANGES_RETENTION`, 30 days). A client whose cursor is older than the
  retention must read the store whole, which it can work out alone: a version is a time.
  `versioned` and `changes` are capabilities; `KeyValueStore` refuses before reaching a driver that
  lacks one, rather than letting a conditional write pass as an ordinary one.

---

## 18. REST

`REST\RESTFulService` turns a service into a CRUD controller for a table. It declares `SERVICE_NAME` (stable,
lowercase words joined by `_` or `.`), `SERVICE_PATH` and `TABLE_NAME`, all required
(`assertDeclared()`); its routes, and their OpenAPI `operationId`, are named `<SERVICE_NAME>.<action>`,
so a client names a service and never depends on its path or table. Its actions are the cases of
`REST\Enums\RESTFulAction` (`get_one`, `get_all`, `get_relation`, `get_candidates`, `update_one`,
`update_all`, `delete_one`, `delete_all`, `create_one`), which drive both the routes and the docs
(`REST\RESTFulApiDoc`; table meta `api.doc.<action>.enabled` turns one doc off).

- Customize an action with `beforeAction()` / `afterAction()` (success only) and
  `static configureRoute()` (once per action at registration), never by re-registering routes.
- **Disable an action by redeclaring `protected static array $available_actions`** in the subclass
  (changing the inherited array would change every service): no route, no docs.
- `KEY_COLUMN` is written as the table names it, short (`id`) or full (`article_id`): it is resolved
  through the table wherever a column is needed, and it also names the route parameter
  (`/articles/:id`).
- Pagination: offset (`max`, `page`) or cursor (`cursor`, `cursor_column`, `cursor_dir`); any cursor
  parameter switches to cursor mode, and mixing it with `page` is an error. Private relations throw
  `ForbiddenException`.
- **A paginated (to-many) relation is not loaded with `relations`**: asking for one answers
  `OZ_RELATION_IS_PAGINATED_AND_SHOULD_BE_RETRIEVED_WITH_DEDICATED_ENDPOINT`. It is read through
  `get_relation` (`{path}/{id}/{relation}`). What `relations` carries is keyed by relation name, then
  by the id of the entity holding it.
- **A row's relatives are written in its own request** (`RESTFulRelationsHelper::processRelations()`,
  inside the row's transaction): a form field named after a relation, one entry or a list of them.
  An entry is created on `POST`, updated on `PATCH`, removed with `_delete` and linked -- an existing
  record, on `POST` or `PATCH` -- with `_attach`; the markers never reach the row. What each does is
  the relation's to decide (gobl: removing unlinks by default, a payload cannot move a relative to
  another row), and a refusal reaches the client as its own `GOBL_ORM_RELATION_*` code with the
  `relation` and the `field`. A `PATCH` naming none of the row's columns writes its relatives only.
- **`get_candidates`** (`{path}/relations/{relation}/candidates`) answers what a relation declaring
  candidates offers, for the row in the `host` query object -- the stored one under the values given
  when it names its key, else one not saved yet -- searched and paged like a list. The relation
  decides them; the target table's read rights decide who may see them; writes are checked against
  the same rule. Providers receive OZone's `Context`: `oz db build` types the generated context so,
  and boot hands the ORM the current one.
- Of the CRUD actions, **`delete_all` alone is refused by default** (`CRUD::assertDeleteAll()`
  authorizes with `false`): a project allows it with a CRUD listener.
- OpenAPI: implement `ApiDocProviderInterface::apiDoc(ApiDoc $doc)`. `ApiDoc` is a facade over the
  `REST\ApiDoc\` builders (`schemas()`, `gobl()`, `parameters()`, `responses()`, `operations()`); its
  own methods delegate to them and stay. Served at `/api-doc-spec.json` and `/api-doc-view.html`
  (`oz.api.doc`).
- **Every public route is documented**: a route the API router serves has an operation in the
  OpenAPI spec (its provider implements `apiDoc()`), a web-only route a page on the OZone
  documentation site (`docs/`). Internal routes (`OZone::INTERNAL_PATH_PREFIX`, sub-requests only)
  are exempt.

---

## 19. CLI and Tooling

`bin/oz` (or `bin/ozone`) runs `oz/index.php`, which loads the project when run inside one. Commands
extend `OZONE\Core\Cli\Command` (`silassare/kli`) and start with `Utils::assertProjectLoaded()` when
they need a project. Each command documents its options (`oz <cmd> --help`): `project`
(`create`, `serve`, `link`, `backup`, `build`), `scopes`, `db`, `migrations`, `services`, `routes`, `settings`,
`users`, `doctor`, `server`, `deploy`, `cron`, `jobs`, `maintenance`.

- **Every process OZone runs is `OZONE\Core\Cli\Process`**, never Symfony's directly: a scope
  build, a provisioning command, a database dump, a cron task's command, the development server, the
  test kit's projects. It exists for what they all have to answer for -- **being killed**. Symfony
  throws `ProcessSignaledException` out of `wait()`, which is where `run()` and `mustRun()` both end
  up, *after* reading the pipes, so what the process printed leaves with the exception; and a killed
  process runs no error handler and no shutdown function of its own, so that output is the only
  account of it there can be. Here a signal is a failing **exit code** instead -- 128 plus the
  signal, as a shell reports it -- with `killedBy()`, `killedPhrase()`, `saidBeforeItDied()` and, for
  a caller holding only a code, `signalFromExitCode()` / `killedPhraseFor()`. `mustRun()` on a killed
  process throws OZone's `RuntimeException` naming the signal, not Symfony's naming a code. A caller
  words its own failure with the phrase (`Provision step "x" was killed by signal 9 (...) on: ...`);
  what it must not do is add a catch of its own or read `getTermSignal()`.
- **A PHP process is started with `Process::php($args, ...)`**, never with `PHP_BINARY`, which is
  the command line's only when this process is one: a request's cron tick (requests mode) starts an
  async job's `oz jobs run` from php-fpm, php-cgi or FrankenPHP (where it is empty). Its binary is
  `Process::phpBinary()`, the one owner of it: `OZ_PHP_CLI_BINARY` (`oz.config`, a group no
  request can write, since it names a program OZone executes) when set, and then strictly an
  executable file; else `PHP_BINARY` under a command-line SAPI; else a `php` beside it, in
  `PHP_BINDIR`, then on PATH, this version's names first (`Process::phpNames()`); else an error
  naming the setting. It runs nothing to find out. `findPhpBinary()` holds the rules with the facts
  of a process passed in, which is how they are tested.
  **Any process started while serving requests gets `Process::CHILD_ENV` and what its caller
  passes, nothing else** -- PHP or not, a cron `CommandTask` included: `Process::start()` applies
  it (`childEnv()`), where `run()`, `mustRun()` and `restart()` all start, so no caller can leave it
  out; a command that needs more names it. A list of what is kept, because under CGI the request is
  environment -- the cookie and the credentials, and whatever a server adds -- and a list of what to
  drop is out of date with the next server. The worker servers' variables go with it: `RR_MODE`,
  `OZ_RUNTIME` in a job's environment would make `oz jobs run` take itself for a worker. A
  project's values are not passed: an OZone process reads its `.env` from the file. A command line
  passes its own on.
  **A host's PHP is the host's** (`Process::hostPhpBinary()`): `oz deploy run` asks the target
  (`HostInterface::findExecutable()`, the same names, directory by directory of its PATH) unless
  `--php` names one, which must be an executable file there; on this machine it is `phpBinary()`.
  `oz deploy init` and `oz jobs supervisor`, which write files for this machine's layout, take this
  machine's or `--php`. A lookup on PATH is `Process::which()` here and `findExecutable()` on a
  host: an executable file, never a directory or a shell builtin.

- **`oz project build`** compiles for production what requests would compile at first use: per
  scope, in a process set up as the scope's `index.php` (`Cli\Build\ScopeBuilder`: its recorded
  kind, its settings and templates, and the project namespace reading `scopes/{name}/`), the compiled
  `.env`, the settings bundles and the route tables; then the class map (`ClassLoader::useClassMap()`)
  and, in classic mode, a preload list (`--no-preload`; Docker: `OZ_PRELOAD=0`): every class of OZone
  and of its first-party packages (`silassare/*`, `psr/*`) that preloading can compile, plus what
  booting and building the routers declared. The list never holds the command line (`Cli\`, Kli),
  tests, the generated ORM classes (their first use initializes the database, through a lazy
  `ClassLoader` namespace), Composer's files, or what extends them. Outside production it only generates the ORM
  classes. **Everything is named after the release**, since `.ozone/` is shared by the releases of an
  `oz deploy` root: `opcache.preload` points to `.ozone/preload.php`, the same script for every
  release, which preloads, when PHP starts, the list of the release `current` points to (of the
  project, outside a deploy root) -- never a release that failed before going live. Preloaded code
  only changes when PHP restarts.

  **It reports what it compiled against what it asked for, and exits non-zero when the two differ.**
  Neither shortfall is an error where it happens -- a settings directory that cannot be bundled is
  read file by file, a route table that cannot be written is compiled per request -- so the build has
  to go and ask: `Settings::warmBundles()` answers bundled, expected and why each failure failed, and
  `OZone::routeTableBuilds()` says whether this release has each router's table. The counts print as
  `2 of 3`, since a bare count can only be judged by someone who already knows what it should be, and
  the result goes to `build.php` in the release's build directory, which `oz doctor check` fails on.
  What a scope process merely *printed* is still only reported (`diagnostics`): a project's own
  output and a dependency's deprecation must not fail a deploy. A scope process that was **killed**
  fails the build with the signal by number and by name and with what it printed before it died:
  Symfony's `wait()` reads the pipes and then throws, so that output has to be taken off the process
  in the catch or it leaves with the exception -- and a killed process runs no handler and no
  shutdown function of ours, so it is the only account of it there can be. Where the reason is named
  is the kernel's log, not PHP's.

  **It records the descriptors it held at its highest and the limit it ran under**, in `build.php`
  and beside a failure. A process that can open no more files reports what it could not read as
  something it could not compile, which makes the reason printed above that line a symptom; and the
  limit a build runs under belongs to whatever started it -- a deploy's shell, a systemd unit, a cron
  job -- not to a shell asked afterwards. `ScopeBuilder` samples `/proc/self/fd` at the boundaries of
  the build's phases and every 64th file of the first-party pass, which catches a descriptor that is
  held and never closed rather than a spike inside one call; the peak is null where there is no
  `/proc`.

- **`install`** (repository root) puts `oz` / `ozone` on `PATH` and nothing else: it only _checks_ PHP,
  the extensions, Composer and git unless `--with-php`. Preparing a server is `oz server provision`.
- **`oz project create`** generates a `composer.json` requiring `silassare/ozone`; every package in its
  graph is on Packagist, so it needs no `repositories` and no credentials.
- **JSON mode** (`--json`, for tools that drive the CLI): `Cli::run()` sees the flag before bootstrap,
  so every output goes through `Cli`: `write()` / `writeLn()` print nothing, `info()` / `warn()` /
  `success()` / `error()` are collected as `messages`, and one with an exit code ends the command in JSON.
  A command answers with `$cli->writeJson([...], $ok, $exit, $msg)`, which writes the envelope of every
  OZone answer (`JSONResponse`: `{error, msg, data, utime}`, the result under `data`, the reported
  messages under `data.messages`). Never `echo` in a command, and a new command a tool drives gets
  `--json` through `withJsonSupport()`.
- **`oz maintenance on|off|status`** (`Maintenance\`): the switch is `data/root/state/maintenance.json`,
  never a setting (a runtime setting compiles new bundles and a new route table), read on every
  request with one stat while off and never cached, so a worker sees it at once. The application's
  state directory whatever the scope, and under `data/` because `.ozone/` may be deleted mid-migration.
  `MaintenanceGate` screens a request in `Context::handle()` before `RequestHook`: an allowed address
  (read through `oz.proxies`) or the cookie of the secret link passes; anything else is **held** and
  routed only so its route's own authentication can show an administrator
  (`MaintenanceGate::admits()`, failing closed on any throwable, refusing a scoped authentication),
  checked in `Context::authenticate()` before the guards; `RouteFound` is dispatched only after that
  check for a held request (`Router::handle()` wraps the authenticator), so no project listener runs
  on a request answered 503. Whatever else stops a held request -- no
  route (refused in `Router::handle()` before `RouteNotFound` can answer), a refused origin, an
  authentication error -- becomes the 503, and a refusal forgets the authentication so the session
  is not written. The `oz:cron` route is exempt (it has its key); `/robots.txt` is not, since a
  crawler answered 503 with `Retry-After` there stops crawling the host until then. A record that
  cannot be read holds everything and pauses the jobs (fail closed). With `--pause-jobs`,
  `CronRunner::tick()` returns false without checking in, `JobsManager::run()` and `runJob()` take
  nothing (jobs stay pending), and request-time garbage collection is skipped. A forced or manual
  run is refused too
  (`forceRunJob()`, `Cron::start()`) unless the caller says `$despite_maintenance` (CLI:
  `oz jobs run --despite-maintenance`, `oz cron start --force`); a job a run handed off before the
  pause (`oz jobs run --handoff`, `JobsManager::runHandedOff()`) is given back pending, untried.
  `oz deploy run --maintenance [--retry-after=]` holds the instance from just before the migrations
  to after go-live and restart, before the health check; it is refused when the live release's `oz`
  cannot answer `maintenance status`, and a failure in between leaves maintenance on and says so.
- **A release given its own `.env` (`oz deploy run --env-file`) holds it and links none**: a `.env`
  written beside the releases would be read at once by the release still serving (`Env` reads the
  file each process), so new settings would go live before the migrations, and stay after a
  rollback. It goes through `HostInterface::writeSecret()`, never a command line, and the
  `Releaser` keeps it out of every step and error. Where a release came from is its record
  (`ReleaseLayout::record()`), written by the `record` step, read by `deploy releases|status`.
- **`oz users grant`** gives a role to an existing user (`Roles::assign()`, restoring a revoked one): the
  way to make the first super admin, never a web installer. `oz doctor check` warns while an installed
  project has none.
- **`oz doctor check [--json]`** reports what the machine and project miss and exits non-zero on a
  failure, including a schema that failed to load at bootstrap. In production it **fails** on a build
  that came out short of what the project asked for (the `Build result` row, read from the release's
  `build.php`) and on a release with **no class map** (the `Production build` row): every build writes
  one, so a release without it was never built or was built by a run that did not finish, and neither
  is drift. Three rows and not one, which a gate grepping for a name has to know. It warns on drift,
  which the next build corrects -- a class map the classes no longer match, a `Preload` list naming
  files changed or gone since the build -- and on a release with no `build.php`, said as its own row
  because an older OZone wrote none and a gate reads a missing row as a row with no news.
- **`oz server provision`**: `Cli\Server\Provisioner::plan()` is a pure function of the options and the
  detected `PackageManager` (so `--dry-run` is honest and every distribution is asserted from one
  machine), and everything that reads or runs on the target goes through `Cli\Server\Interfaces\HostInterface`:
  `LocalHost` (this machine) or `SshHost` (`--host=user@host[:port]`, `--identity`, on `oz server provision|status`
  and `oz deploy run|rollback|releases|logs|status`). Detection, the `ProvisionStep` checks (`fn (HostInterface $host)`), the
  manifest, the root check and `ReleaseLayout` all take the host: **never read the target with PHP's file
  functions**, or `--host` acts on the wrong machine. `SshHost` uses the system client (agent, one reused
  connection, host keys accepted on first sight), plain POSIX shell (BusyBox answers too) and standard input
  for files; `OZ_SSH_COMMAND` replaces the client, as `GIT_SSH_COMMAND` does. `oz deploy run --host` copies a
  local archive or bundle file to `{root}/uploads/` first.
  `/etc/ozone/provision.json` records each applied step: a second run is a diff, and nothing the
  manifest does not claim is touched. **The firewall step allows SSH before it denies anything, and
  it is the last step.** `phpExtensionPackage()` returns null for extensions built into PHP. Debian
  (apt) and Alpine (apk) are verified against real containers (`isVerified()`); dnf and pacman are
  written from their documented package splits and warn; Homebrew is refused as a server target.
- **A program is what PHP hands a request to** (`Programs\Program`, `oz.programs`, a group no request
  can write since it names commands OZone runs): one JSON request in, one JSON object out, spawned
  per call or long-lived on `.ozone/run/{name}.sock`, the exchange identical so a program's code is
  the same in both. OZone names no runtime: Node is what a plugin configures, and `--node` on
  `oz server provision` only knows how to install it. `socketPath()` computes and never creates: the
  directory is made by what starts the program (the unit's `ExecStartPre`, the Docker image), and
  Linux refuses a socket path over 107 bytes, which is checked.
- **`oz deploy`**: `init` is a pure plan of `DeployFile`s (`--dry-run` lists them) and never overwrites
  without `--force`; `--target=docker` copies `conf/docker/`, `--target=bare` generates nginx vhosts
  (each scope's `server_name` read from its own `oz.request.php`), PHP-FPM pools, systemd and
  logrotate files, and a PHP-FPM `conf.d` file turning preloading on (`--no-preload`): read once by
  the PHP-FPM master for every pool, so one project per PHP-FPM server can preload. Cron is a systemd
  timer running `oz cron run` (`--cron=timer`, the default) or `oz cron work` as a service
  (`--cron=daemon`); the Docker sample runs `oz cron work` in its `cron` container. `Cli\Deploy\DeployTemplates` renders `oz_templates/gen/deploy/` by `__TOKEN__`
  substitution, not Blate (nginx and GitHub `${{ }}` braces collide with it), and **throws on a token
  it did not replace**. `run` is an atomic release from one source -- a git repository, URL, path or bundle file, at a branch, tag or
  full commit hash (fetched, then checked out: `git clone --branch` takes no commit), or a tar archive
  (`--archive`) -- whose `prepare`, `checkout`, `link-shared`,
  `dependencies`, `link-public`, `orm`, `migrations`, `build` and `doctor` all run **before** `go-live` (a
  temporary symlink plus `mv -T`), so a failure leaves the live release serving. `doctor` is `oz doctor
  check` on the target server, so a plugin's check that fails there (a program the project runs and the
  server lacks) stops the release: a check belongs in the doctor, never in a step of its own. A failed
  health check moves
  `current` back; `prune` never removes what `current` resolves to, and its failure is reported
  (`Releaser::run()` answers it under `warnings`) and never rolls back a release that went live.
  `.env`, `data/` and `.ozone/` live
  in the deploy root and are linked into each release. **The `backup` step** (`Releaser::STEP_BACKUP`)
  dumps the database to `<root>/backups/<release>.dump` right before the migrations (`oz db backup
  --file`, whole or absent: a `.done` record beside it); a failure after it restores it (`oz db
  restore`), and so does `oz deploy rollback`, from the earliest release left that took one
  (`Releaser::backupToRestore()`), refusing a missing one unless `--code-only`. `--json-stream`
  streams each step as a JSON line (`Cli::writeJsonEvent()`), and the record keeps the note, the
  steps' durations, the log and the rollback. Releases are ordered naturally (`v10` after `v9`).
- **A project's state copied**: `oz project export` / `oz project import` (`Cli\Copy\ProjectState`,
  rows through `Cli\Copy\PortableRows`, dumps through `Cli\Db\NativeDump`). One `.tar.gz` with a
  `manifest.json`; parts chosen per copy; the database native (default), portable (JSON lines in
  foreign-key order, needed across engines and to anonymise) or both; `.env` sealed with `DoCrypt` under a key read from stdin, the target's
  `OZ_DB_*`/`OZ_MINIO_*` kept unless `--take-connections`. Columns marked
  personal (meta `personal`, `Columns\PersonalData`, on the column or its type) are replaced on an
  import into this machine. `--root`/`--host` run the command on a deploy root's live release and
  carry the archive with `HostInterface::upload()`/`download()`; the key never leaves this machine.

---

## 20. Testing

PHPUnit 9, run **in Docker through `make`** (`docker/compose.yaml`: PHP with OZone's extensions and
tools — including `mysqldump`, `pg_dump` and `ext-pcntl`, which the CLI shells out to or needs —
plus MySQL, PostgreSQL, Redis, MinIO, ClamAV and the worker servers). The host needs only Docker and
`make`. Each target is described by its `##` comment in the `Makefile`: `test` (every suite that
answers for the code), `test-unit`, `test-services`, `test-runtimes`, `test-integration`, `ci` (what
CI runs), `test-provision` (**not** part of `test` or `ci`: it builds containers and drives them over
SSH, so an unreachable package mirror or a container the kernel kills fails it with nothing wrong in
`oz/`, and as a prerequisite it stopped the run before `test-integration`; run it when the
provisioning code changes, and before a release), `test-nginx` (in `ci`, on the host: the vhost
`oz deploy init` writes for scopes sharing a host, read by a real nginx and PHP-FPM, Debian's own over
`debian:13-slim`, built once), `lint`, `cs`, `fix`, `shell`, `down`, ...

**Three tiers of re-running**, the cadence of every repository of the suite, with the same words
everywhere (the `Makefile`'s own comments say what each one skips):

- `make check` -- **every change**: `cs` and `lint`, on the host, both cached. `make check-full`
  is the same two with the caches ignored, and is what `make ci` runs.
- `make test-unit FILTER=Router` or `FILE=tests/Router/RouterTest.php`, and the same on
  `make test-integration` -- **a feature is done**: one class or one case of the suite that covers
  it. A path given as `FILE` wins over the suite the target selects, so it names a file of that
  suite.
- `make test`, then `make ci` -- **in a batch, at a milestone the owner names, and before a release or
  a deploy**: every
  suite, the service and runtime servers included. Start it in the background and carry on working.

The tiers are about re-running, never about writing: a feature's test is written with the feature.
A failure in a narrowed run is fixed once from what it said; the full target confirms it in the next
batch, never in a rerun loop.

- **Never create a `phpunit.xml`**: PHPUnit prefers it over `phpunit.xml.dist`, it is git-ignored, and
  it would silently decide which servers the suites see. The targets pass `-c phpunit.xml.dist`;
  server addresses come from the environment compose exports.
- Groups needing a server are excluded by default and **fail instead of skipping** when their target
  runs them without the server: `redis`, `minio`, `clamav` (`make test-services`), `frankenphp`,
  `roadrunner`, `swoole` (`make test-runtimes`, which recreates the server containers so they run the
  current code), `provision` (`make test-provision`, on the host: it drives Docker itself, and the system
  `ssh` client for the sshd containers of `ServerOverSshTest`), `nginx` (`make test-nginx`, on the
  host as well).
- **The test kit is part of OZone** (`oz/Testing/`, `OZONE\Core\Testing`), so a plugin or an app tests
  the way OZone does: `Sandbox`, `SandboxApp`, `OZTestProject`, `DbTestConfig`, `ServiceEnv`,
  `IntegrationTestCase` and the `Requires*Trait`s. It is never preloaded (`ScopeBuilder`), and only
  `IntegrationTestCase` and the traits need PHPUnit. It finds the running Composer autoloader and root
  package through Composer's runtime API (`ClassLoader`, `InstalledVersions`), since OZone may be the
  root package or a dependency.
- **Sandbox**: `tests/autoload.php` (the one bootstrap of both suites) creates a throwaway project
  (`Sandbox::create()`: `.env` with fresh keys, `data/`, the ORM classes of every enabled namespace
  and the SQLite schema, built by `oz/Testing/sandbox_build.php` in a separate process) and
  bootstraps `SandboxApp` on it (`Sandbox::bootstrap()`), so tests never touch the repository's
  `data/` or `.ozone/`. **Pass the same settings sources to both** (the suite's `tests/settings/`):
  the build and the suite must see one schema. The worker servers serve the same kind of sandbox
  (`tests/Support/Servers/`). **In a sandbox run `OZ_PROJECT_DIR` is the working directory, not the
  sandbox**: a project sets that constant before it requires the autoloader and a test runner cannot,
  `vendor/bin/phpunit` loading the autoloader before its bootstrap file. Sources are classified
  against it, so the repository the suite runs from reads as the project (last) and the sandbox's own
  directories as plugin sources (before it). It bites a suite testing a package that **ships settings
  of its own**, as a plugin may: neither the sources passed here nor `Settings::set()` can override
  one of that package's keys, so give such a test the value rather than setting it, and leave what a
  real project reads to an integration test that resolves the package into `vendor/`.
- Unit tests live under `tests/` by namespace (`OZONE\Tests`), extend `TestCase`, and declare
  `#[CoversClass]` (the fixer adds `#[CoversNothing]` otherwise). PHPUnit reads **attributes only**:
  a doc-comment `@covers`, `@dataProvider` or `@group` is ignored and never reported, so a test left
  with one runs with no arguments. `TestUtils::router()` is a pre-populated router.
- `make lint` regenerates OZone's ORM classes in the git-ignored `.ozone/build/plugins/` first
  (`tests/orm_build.php`), which psalm scans for types without analysing.

### Integration tests (`tests/Integration/`)

They run `bin/oz` subprocesses in real projects (`OZTestProject`, in `/tmp/_oz_tests_/projects/`), on
SQLite, MySQL **and** PostgreSQL: `DbTestConfig::allConfigured('<class tag>')` throws when MySQL or
PostgreSQL is not configured (`OZ_TEST_ALLOW_PARTIAL=1` to run on what is). The tag keeps each class's
SQLite file apart.

- `OZTestProject::create($name, $deps, $shared, $fresh, $repositories)` pins every package of the
  running repository's graph (OZone's, or the plugin's) to the version its `composer.lock` records (a
  branch to its commit; a package the lock took from a path repository is resolved from that directory
  again), resolves `silassare/ozone` from the repository through a path repository when OZone is the
  root package, adds `$repositories` as path repositories, and caches `vendor/` by a hash of that
  dependency set, so `composer install` runs only when it changes. A project directory reused from
  an earlier run (or left by a killed one) is relinked to the current set's `vendor/`: after a
  `composer update` in OZone, no test project runs on the dependencies it was created with. Inject DB and other
  values with `writeEnv()`, settings with `setSetting()`, stubs with `writeFileFromStub()` (from the
  directory `useStubsDir()` set, `tests/Integration/Stubs/` here), run commands with `oz(...)`, and
  `destroy()` in `tearDownAfterClass()`.
- **Never combine `#[Depends]` with a data provider** (PHPUnit cannot pass values across data sets):
  every method takes the provider, and projects are shared through a `private static array $projects`
  keyed by RDBMS, created by the first method in declaration order.
- **Setup order**: `oz db build --build-all --class-only`, then **`$proj->cleanDb()`**, then the first
  migration. Every class shares one database on MySQL and PostgreSQL, and MySQL scopes foreign key
  constraint names to the schema, so a class that skips `cleanDb()` passes alone and fails in a full
  run. Table names are already apart (each project gets a random `OZ_DB_TABLE_PREFIX`).
- One focused class per feature: `OZONE\Tests\Integration\{Feature}\{Class}Test`.

---

## 21. Conventions

- Layout: `OZONE\Core\{Module}\{Class}` -> `oz/{Module}/{Class}.php`, with `Interfaces\`, `Events\`,
  `Traits\`, `Enums\` sub-namespaces. Classes split out of a large one are grouped in one
  sub-namespace, and the original keeps its methods as delegates.
- Global helpers: `app()`, `db()`, `env()`, `oz_logger()`, `oz_trace()`.
- HTTP errors extend `Exceptions\BaseException` (`BadRequestException` 400, `InvalidFormException`
  400, `UnauthorizedException` 401, `ForbiddenException` 403, `NotFoundException` 404,
  `MethodNotAllowedException` 405); throw them from guards, middlewares and handlers.
- `AuthUserEntityTrait` is applied to tables `AuthUsersRepository::isTableSupported()` recognizes, and
  `FileEntityTrait` to `oz_files`, when the ORM classes are generated.

---

## 22. Dependencies

PHP 8.5+; MySQL by default (SQLite and PostgreSQL supported). Required extensions are in
`composer.json` (`oz doctor check` checks them). Packages: `silassare/gobl` (ORM, DBAL, code generation),
`silassare/kli` (CLI), `silassare/blate` (templates), `silassare/php-utils` (`Event`, `Store`,
`PathUtils`, ...), `intervention/image` (images, only behind `FS\Images\Interfaces\ImageProcessorInterface`:
the driver is libvips, Imagick or GD, whichever the server has first, `OZ_IMAGE_DRIVER`; the test image
has all three and every driver is held to the same renditions; a filter token is bounded before anything is rendered,
a project's own too: `ImageTokenInterface::canonical()` must snap its values), `symfony/process`, `zircote/swagger-php`,
`psr/http-message`, `psr/log`.

The four `silassare/*` packages are first-party: **read their instructions before using them** —
`vendor/silassare/{gobl,kli,php-utils,blate}/.github/copilot-instructions.md` — and never guess at
their APIs.

---

## 23. Benchmarks

`tests/Benchmark.php` is a fluent harness; `tests/run_benchmarks.php` (`make benchmark`) compares each
run with `tests/benchmark-baseline.json` and prints only regressions or improvements.

`make benchmark-http` (`docker/bench/`, on the host) measures HTTP throughput with wrk: OZone, Laravel
and Symfony served identically (FrankenPHP, PHP 8.4, OPcache, production settings), once per request
and in worker mode, each server alone on CPUs 0-3 and wrk on 4-7. OZone is served as deployed: a
copy installed with `--no-dev`, its schema installed through a migration (`OZ_TEST_SERVER_INSTALLED`).
Numbers are only comparable within one run on one machine. Add an entry
when you introduce or change a hot path — routing, per-request validators or column types, cache
access, crypto helpers, URI / HTTP message handling, anything O(n) per request or per row — labelled
`area_operation[_variant]` (`router_find_static`, `hasher_hash64`).
