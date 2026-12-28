<?php

namespace Luany\Core\Routing;

/**
 * RouteRegistrar
 *
 * Returned by Router::addRoute() to allow fluent chaining:
 *
 *   Route::get('/users', [UserController::class, 'index'])
 *       ->name('users.index')
 *       ->middleware(MyCustomMiddleware::class);
 *
 * Both $route and $namedRoutes are held by reference so that any
 * mutation here is immediately visible to the Router instance.
 */
class RouteRegistrar
{
    /** @var array<string, mixed> Reference to the route entry inside Router::$routes */
    private array $route;

    /** @var array<string, string> Reference to Router::$namedRoutes */
    private array $namedRoutes;

    /**
     * @param array<string, mixed>  $route
     * @param array<string, string> $namedRoutes
     */
    public function __construct(array &$route, array &$namedRoutes)
    {
        $this->route       = &$route;
        $this->namedRoutes = &$namedRoutes;
    }

    /**
     * Assign a name to this route AND register it in the named-routes index.
     */
    public function name(string $name): self
    {
        $this->route['name']       = $name;
        $this->namedRoutes[$name]  = $this->route['uri'];  // ← Key fix
        return $this;
    }

    /**
     * Cache the page this route renders (luany/framework 1.17).
     *
     * The framework records which tables and rows the page read and serves
     * the stored page to visitors without a session until one of them
     * changes, or $ttl seconds pass. $tags adds tags of your own, for data
     * the database cannot see (forget them with page_cache()->forget()).
     *
     *   Route::get('/posts/{post}', [PostController::class, 'show'])->cache(ttl: 3600);
     *
     * A page that reads a cookie or a header is not stored, because it could
     * show one visitor's to the next, unless $vary names it: one page is then
     * kept for each value.
     *
     *   ->cache(ttl: 600, vary: ['cookie:currency', 'header:X-Country'])
     *
     * 'attribute:name' is a value your middleware attached with setAttribute().
     *
     * @param array<int, string> $tags
     * @param array<int, string> $vary
     */
    public function cache(int $ttl, array $tags = [], array $vary = []): self
    {
        if ($ttl < 1) {
            throw new \InvalidArgumentException('cache(): ttl must be at least 1 second.');
        }
        foreach ($tags as $tag) {
            if (!is_string($tag) || $tag === '') {
                throw new \InvalidArgumentException('cache(): tags must be non-empty strings.');
            }
        }

        foreach ($vary as $name) {
            if (!is_string($name) || preg_match('/^(cookie|header|attribute):[^\s*]+$/', $name) !== 1) {
                throw new \InvalidArgumentException("cache(): vary takes 'cookie:name', 'header:Name' or 'attribute:name'.");
            }
        }

        $this->route['cache'] = ['ttl' => $ttl, 'tags' => array_values($tags)] + ($vary === [] ? [] : ['vary' => array_values($vary)]);
        return $this;
    }

    /**
     * Add one or more middleware to this route.
     */
    /** @param class-string|array<int, class-string|object>|object $middleware */
    public function middleware(mixed $middleware): self
    {
        $list = is_array($middleware) ? $middleware : [$middleware];
        foreach ($list as $m) {
            $this->route['middleware'][] = $m;
        }
        return $this;
    }
}