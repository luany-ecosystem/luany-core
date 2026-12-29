# Changelog — luany/core

All notable changes to this package are documented here.
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).
Versioning follows [Semantic Versioning](https://semver.org/).

---

## [1.7.1] — 2026-12-29

### Fixed
- A response with `WWW-Authenticate` was always sent as 401, and one with `Location` as 302 unless it was 201 or a redirect. The status is now the one it was given. Only `Location` on a 200 is still sent as 302, as before.

## [1.7.0] — 2026-12-29

### Added
- **`Response::file($path)`** and **`Response::download($path, 'name.pdf')`** send a file, or an open stream, in pieces: a file of any size takes the same memory. The browser can ask for a part of it (seeking in a video, resuming a download), and gets a 304 when it has it already. Names in any language are kept.
- `Response::disposition()` and `Response::withoutHeader()`.

## [1.6.1] — 2026-12-28

### Fixed
- An invalid `Host` or another header the client sent made `$request->toPsr()` and PSR-15 middleware fail with the exception of the PSR-7 library, and the visitor got a 500. They now throw `BadRequestException`, which luany/framework 1.18.2 answers with 400. It extends `InvalidArgumentException`, as before.

## [1.6.0] — 2026-12-28

### Changed
- **Finding a route no longer tests every route.** The router keeps an index by exact URI and by the literal segments before the first placeholder, and only tests the routes that can match. The first registered route that matches still wins, and 404 and 405 work as before.
  - `luany optimize` / `Route::cache()` stores the index in the route cache file. Cache files written by earlier versions still load.
- **Route parameters and static segments are matched decoded.** `/tags/S%C3%A3o%20Tom%C3%A9` gives the action `São Tomé`, and `Route::get('/sobre-nós')` matches what browsers send. An encoded `/` or NUL stays encoded. `$request->uri()` is still the path as sent: middleware that compares it with a text must decode it. Remove any `rawurldecode()` of your own.
- Needs luany/framework 1.18 when used with it: 1.17 would ignore `vary` and share one page between visitors.
- A route that uses the same parameter name twice (`/posts/{id}/comments/{id}`) throws when it is registered. It never matched before.

### Added
- `Router::aroundAction()`: run something around the action, inside every middleware. luany/framework 1.18 uses it for the page cache.
- `->cache(vary: ['cookie:currency', 'header:X-Country', 'attribute:plan'])`: keep one page for each value of a cookie, a header or an attribute your middleware set.
- `Request::rawBody()`, for signed webhooks; `Request::hasMalformedJson()`; `Request::attributes()`; `Request::trackReads()` / `reads()`.
- `Route::resource(..., ['parameter' => 'comment'])` for nested resources.
- `FileRateLimiter::prune()`; both rate limiters now delete windows that have ended.

### Fixed
- **A URL such as `/time/12:30` was served as the home page, and `//admin/users` as `/users`.**
- **A form with `_method[]=x` was a fatal error**, before the application could handle it.
- Fields of a real `PUT`, `PATCH` or `DELETE` form were lost (multipart needs PHP 8.4).
- JSON sent as `Application/JSON` or `application/vnd.api+json` was ignored.
- `_method` had no effect on requests that came through PSR-7 (RoadRunner).
- A PSR-15 middleware dropped the request's attributes, its `photos[]` uploads and the original body for everything after it.
- `Route::cache()` could write a file that broke every request, when a `Route::view()` had a closure in its data.
- A malformed range in the trusted proxies (`10.0.0.0/`) trusted every client. `X-Forwarded-For` with a port, and IPv4 proxies seen as `::ffff:…`, now work.
- `hasFile('photos')` for `photos[]`; numeric names in `only()` and `all()`; `Response::json()` keeps your `Content-Type`; `cookie()` refuses a `;` in the path or domain.

## [1.5.0] — 2026-12-27

### Added
- **`->cache(ttl: …, tags: […])` on a route**: marks the page for luany/framework's automatic page cache (1.17).
  - The settings are stored on the route and survive the route cache.
  - The TTL is required, and must be at least 1 second.
- **`Request::attribute()` / `setAttribute()`**: values attached to a request while it is handled. The router sets `route` to the matched route (`method`, `uri`, `name`, `cache`), so middleware can see which route ran.
- **`Router::match(Request)`**: the route `handle()` would run for a request (`method`, `uri`, `name`, `cache`), or null. It runs nothing: no binding, no middleware, no action.
- **`Router::hasCachedRoutes()`**: whether any route uses `->cache()`.

## [1.4.0] — 2026-11-16

### Fixed
- `Request::fromGlobals()` no longer strips part of the path when PHP's built-in server (`luany serve`) reports a path with an extension as `SCRIPT_NAME` — routes such as `/en/search.json` or `/sitemap.xml` now match in development.
- Route parameters bound to an `int` / `float` action argument are converted to that type; a segment that is not a valid number (e.g. `/users/abc` for `int $id`) now throws `RouteNotFoundException` (404) before route middleware runs, instead of a `TypeError` (500). Applies to the default invocation and to custom invokers (matched by name, then position).
- Short controller names (`['UserController', 'show']`) are now resolved in the skeleton's `App\Controllers\` namespace first, then in `App\Http\Controllers\` as before.
- Route-cache docblocks (`Route::cache()`, `Router::saveToCache()`, `RouteCache`) no longer claim closure routes are "silently excluded" — `RouteCache::store()` throws and lists them, as documented in the README.

## [1.3.0] — 2026-11-11

### Added
- **PSR-15 middleware** in the pipeline (instances or class names), wrapped by `Psr\Psr15Middleware`. (#13)
- **`Psr\RequestHandler`** — exposes the router / kernel as a PSR-15 `RequestHandlerInterface` for PSR-15 servers and long-running workers. (#13)
- **PSR-7 conversion** — `Request::toPsr()` / `fromPsr()`, `Response::toPsr()` / `fromPsr()` (headers, cookies, JSON bodies, uploaded files). (#13)
- **PSR-11** — `Pipeline::useContainer(ContainerInterface)`. (#13)
- `Psr\Psr17` — PSR-17 factory registry with auto-detection of nyholm/psr7 and guzzlehttp/psr7.
- `Request::queryParams()`, `files()`, `serverParams()`, `cookies()`; `Response::rawCookie()`.

### Changed
- Requires the PSR interface packages `psr/http-message`, `psr/http-factory`, `psr/http-server-middleware`, `psr/http-server-handler`, `psr/container` (interfaces only — no implementation is forced).

---

## [1.2.0] — 2026-11-11

### Added
- `Router::setInvoker(?callable)` — hook that controls how route actions are called. It receives the action callable, the `Request` and the route parameters keyed by name (after model binding), so frameworks can inject services into controller methods by type and parameters by name. Without an invoker, actions keep receiving `($request, ...$params)` positionally. (luany-ecosystem/luany-framework#11)

---

## [1.1.0] — 2026-11-10

### Security
- `Route::view()` no longer merges `$_GET` into view data — query strings could override developer variables (e.g. `?isAdmin=1`) (#3).
- `Request::ip()` ignores `X-Forwarded-For` unless `REMOTE_ADDR` is a trusted proxy (`Request::setTrustedProxies()`); the chain is walked right-to-left (#4).
- CORS: `['*']` + `allowCredentials` now throws; `Vary: Origin` is sent; subdomain patterns are scheme-aware and no longer match look-alike suffixes (#5).
- Named-route parameters are URL-encoded (#11).

### Added
- Dependency-injection hook: `Pipeline::setDefaultResolver()`, `new Pipeline($resolver)`, `Router::setResolver()` — controllers and middleware with constructor dependencies now work (#2).
- `Request::isSecure()`, `Request::setTrustedProxies()`, `Request::stripBasePath()`.
- `Response::cookie()` / `forgetCookie()` (multiple `Set-Cookie` headers, secure defaults), `getCookies()`, `setProtocolVersion()`; complete status-text table (#10).
- `Router::bindModel()`; `Route::model()` bindings survive the route cache.
- `ViewAction` — cacheable action behind `Route::view()`.

### Fixed
- `HEAD` requests match `GET` routes and return headers without a body (#6).
- Static route segments are regex-escaped (`/v1.0` no longer matches `/v1X0`); compiled patterns are memoised (#7).
- Sub-folder installs only strip the base path on a segment boundary (#8).
- Route cache refuses uncacheable routes with a clear list instead of silently dropping them or writing a file that fatals on load; writes are atomic (#9).
- `Response::json()` substitutes invalid UTF-8 instead of returning an empty body; other errors throw `JsonException` (#10).
- `getNamedRoute()` throws on missing parameters and appends extra ones as a query string (#11).
- `FileRateLimiter::attempt()` holds an exclusive lock across read-modify-write (#12).

### Upgrade notes
- `CorsMiddleware(allowedOrigins: ['*'], allowCredentials: true)` must list origins explicitly.
- Behind a proxy, call `Request::setTrustedProxies([...])` to keep real client IPs.
- `Route::cache()` throws if any route uses a closure action.

---

## [1.0.0] — 2026-03-23

### Added
- `Request::body(): array` — returns parsed request body fields only (POST or decoded JSON). Distinct from `all()` which merges body + query string. Used by `validate()` helper and all generated controllers.
- `Route::getRouter(): Router` — alias for `router()`. Used by application `route()` helper to resolve named routes.
- `Route::getRoutes(): array` — static facade over `Router::getRoutes()`. Used by the `route:list` CLI command to display registered routes.

### Fixed
- Missing `use Luany\Core\Routing\Route` import in `RouterTest` caused `Class not found` error when running `test_get_router_alias_returns_same_instance` and `test_get_routes_returns_all_registered_routes`.

---

## [0.2.4] — Phase 4

### Added
- `MethodNotAllowedException` — thrown by `Router` when a URI matches but the HTTP method does not. Distinct from `RouteNotFoundException` (404). Carries `getAllowedMethods()` and `getAllowHeaderValue()` per RFC 7231 §6.5.5.
- `CorsMiddleware` — handles CORS preflight (OPTIONS → 204) and actual requests. Supports wildcard `*`, specific origin allowlists, wildcard subdomains `*.example.com`, `allowCredentials`, `exposedHeaders`, `maxAge`.
- `RateLimitMiddleware` — applies rate limiting via a pluggable `RateLimiterInterface`. Returns 429 with `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `Retry-After` headers.
- `RateLimiterInterface` — contract for `attempt()`, `remaining()`, `availableAt()`, `tooManyAttempts()`, `reset()`.
- `InMemoryRateLimiter` — static in-process store. Suitable for testing and development.
- `FileRateLimiter` — JSON file-backed store with `flock()` concurrency safety. Suitable for single-server production.
- `RouteCache` — serialize the route table to a PHP file (`store()`) and reload it (`load()`), bypassing `routes/http.php` on every request in production.
- `Route::bind(string $param, callable $resolver)` — register a custom route parameter resolver (model binding).
- `Route::model(string $param, string $modelClass)` — shorthand binding via `$modelClass::find($id)`.
- `Route::cache()` / `Route::loadCache()` / `Route::clearCache()` — route caching API.
- `Route::apiResource()` — resource routes without `create` and `edit` form routes.
- `Route::group(array $attributes, callable $callback)` — combine `prefix` and `middleware` in one call.
- `RouteGroup` — fluent `prefix()` + `middleware()` + `group()` chaining.
- `RouteRegistrar` — returned by `addRoute()`, enables `.name()` and `.middleware()` fluent chaining on individual routes.

---

## [0.2.3]

### Fixed
- Route parameter values no longer pollute the `$_GET` superglobal. Extracted params are passed directly to the action without modifying PHP globals.

---

## [0.2.2]

### Added
- `Request::cookie(string $key, mixed $default): mixed` — read a cookie value by name.
- `Request::hasCookie(string $key): bool` — check if a cookie is present.
- `Request::$cookies` — populated in `fromGlobals()` from `$_COOKIE`.

### Fixed
- Cookies were not assigned in the `Request` constructor, causing `cookie()` to always return the default.

---

## [0.2.1]

### Added
- `RouteNotFoundException` — `Router::handle()` now throws this exception instead of returning a 404 `Response` directly. Allows the application `Handler` to render a styled 404 view.

---

## [0.2.0] — Initial implementation

### Added
- `Request` — `fromGlobals()`, `method()`, `uri()`, `input()`, `query()`, `post()`, `all()`, `only()`, `except()`, `has()`, `filled()`, `file()`, `hasFile()`, `header()`, `headers()`, `server()`, `ip()`, `userAgent()`, `url()`, `isAjax()`, `expectsJson()`. HTTP method override via hidden `_method` field. JSON body auto-parsing.
- `Response` — `make()`, `json()`, `redirect()`, `notFound()`, `unauthorized()`, `forbidden()`, `serverError()`, fluent `status()`, `body()`, `header()`, `withHeaders()`, `send()`.
- `Pipeline` — `send()` / `through()` / `then()` middleware chain with `array_reduce` composition.
- `MiddlewareInterface` — `handle(Request $request, callable $next): Response`.
- `Route` facade — `get/post/put/delete/patch/any`, `resource()`, `view()`, `middleware()`, `prefix()`, `handle()`, `dispatch()`, `reset()`, `setViewRenderer()`.
- `Router` — two-pass URI matching (404 vs 405), named routes, group context stack.

### Removed
- `AuthMiddleware` — removed from core. Core is pure HTTP infrastructure; authentication middleware belongs in the application layer.