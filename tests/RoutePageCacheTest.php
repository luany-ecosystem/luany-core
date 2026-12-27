<?php

namespace Luany\Core\Tests;

use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Core\Routing\RouteCache;
use Luany\Core\Routing\Router;
use PHPUnit\Framework\TestCase;

final class PageCacheTestController
{
    public function show(): Response
    {
        return Response::make('ok');
    }
}

class RoutePageCacheTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router();
    }

    public function test_cache_is_stored_on_the_route(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/posts/{id}', [PageCacheTestController::class, 'show'])
            ->name('posts.show')
            ->cache(ttl: 600, tags: ['menu']);

        $this->assertSame(['ttl' => 600, 'tags' => ['menu']], $router->getRoutes()[0]['cache']);
    }

    public function test_routes_without_cache_have_no_entry(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/', [PageCacheTestController::class, 'show']);

        $this->assertArrayNotHasKey('cache', $router->getRoutes()[0]);
    }

    public function test_ttl_is_required_and_positive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Router())->addRoute('GET', '/', [PageCacheTestController::class, 'show'])->cache(ttl: 0);
    }

    public function test_tags_must_be_strings(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Router())->addRoute('GET', '/', [PageCacheTestController::class, 'show'])->cache(60, ['']);
    }

    public function test_the_matched_route_is_attached_to_the_request(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/posts/{id}', [PageCacheTestController::class, 'show'])->name('posts.show')->cache(60);
        $request = new Request('GET', '/posts/7');

        $router->handle($request);

        $this->assertSame(
            ['method' => 'GET', 'uri' => '/posts/{id}', 'name' => 'posts.show', 'cache' => ['ttl' => 60, 'tags' => []]],
            $request->attribute('route')
        );
    }

    public function test_head_requests_see_the_get_route(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/', [PageCacheTestController::class, 'show'])->cache(60);
        $request = new Request('HEAD', '/');

        $router->handle($request);

        $this->assertSame(60, $request->attribute('route')['cache']['ttl']);
    }

    public function test_cache_survives_the_route_cache(): void
    {
        $file = sys_get_temp_dir() . '/luany_page_cache_routes_' . uniqid() . '.php';
        $router = new Router();
        $router->addRoute('GET', '/posts', [PageCacheTestController::class, 'show'])->cache(120, ['posts-menu']);
        $router->saveToCache($file);

        $loaded = new Router();
        $loaded->loadFromCache($file);
        RouteCache::clear($file);

        $this->assertSame(['ttl' => 120, 'tags' => ['posts-menu']], $loaded->getRoutes()[0]['cache']);
    }

    public function test_request_attributes(): void
    {
        $request = new Request('GET', '/');

        $this->assertNull($request->attribute('missing'));
        $this->assertSame('x', $request->attribute('missing', 'x'));

        $request->setAttribute('tenant', null);
        $this->assertNull($request->attribute('tenant', 'default'), 'a null value is still a value');
    }

    public function test_match_tells_the_route_without_running_it(): void
    {
        $ran = false;
        $this->router->addRoute('GET', '/a/{id}', function () use (&$ran) { $ran = true; return 'a'; }, 'a')->cache(30, ['x']);
        $this->router->addRoute('GET', '/b', fn () => 'b');

        $match = $this->router->match(new Request('HEAD', '/a/7'));

        $this->assertSame(['method' => 'GET', 'uri' => '/a/{id}', 'name' => 'a', 'cache' => ['ttl' => 30, 'tags' => ['x']]], $match);
        $this->assertFalse($ran);
        $this->assertNull($this->router->match(new Request('GET', '/b'))['cache'] ?? null);
        $this->assertNull($this->router->match(new Request('POST', '/b')));
        $this->assertNull($this->router->match(new Request('GET', '/nowhere')));
    }

    public function test_has_cached_routes(): void
    {
        $this->router->addRoute('GET', '/b', fn () => 'b');
        $this->assertFalse($this->router->hasCachedRoutes());

        $this->router->addRoute('GET', '/a', fn () => 'a')->cache(30);
        $this->assertTrue($this->router->hasCachedRoutes());
    }

    public function test_the_first_matching_route_decides_even_when_a_later_one_is_cached(): void
    {
        $this->router->addRoute('GET', '/posts/new', fn () => 'form');
        $this->router->addRoute('GET', '/posts/{slug}', fn () => 'post')->cache(60);

        $this->assertNull($this->router->match(new Request('GET', '/posts/new'))['cache']);
        $this->assertSame(60, $this->router->match(new Request('GET', '/posts/hello'))['cache']['ttl'] ?? null);
    }
}
