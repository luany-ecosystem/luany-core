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
     * @param array<int, string> $tags
     */
    public function cache(int $ttl, array $tags = []): self
    {
        if ($ttl < 1) {
            throw new \InvalidArgumentException('cache(): ttl must be at least 1 second.');
        }
        foreach ($tags as $tag) {
            if (!is_string($tag) || $tag === '') {
                throw new \InvalidArgumentException('cache(): tags must be non-empty strings.');
            }
        }

        $this->route['cache'] = ['ttl' => $ttl, 'tags' => array_values($tags)];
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