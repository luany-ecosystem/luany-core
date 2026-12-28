<?php

namespace Luany\Core\Tests;

use Luany\Core\Exceptions\MethodNotAllowedException;
use Luany\Core\Exceptions\RouteNotFoundException;
use Luany\Core\Http\Request;
use Luany\Core\Routing\RouteIndex;
use Luany\Core\Routing\Router;
use PHPUnit\Framework\TestCase;

class RouteIndexTest extends TestCase
{
    /** What the router did before the index: test every route, in order. */
    private static function linear(array $routes, string $method, string $uri): string
    {
        $allowed = [];
        foreach ($routes as [$verb, $pattern]) {
            $regex = '#^' . preg_replace('/\\\\\{([a-zA-Z_][a-zA-Z0-9_]*)\\\\\}/', '(?P<$1>[^/]+)', preg_quote($pattern, '#')) . '$#';
            if (!preg_match($regex, $uri)) {
                continue;
            }
            if ($verb === $method || $verb === 'ANY' || ($method === 'HEAD' && $verb === 'GET')) {
                return "{$verb} {$pattern}";
            }
            $allowed[] = $verb;
        }

        return $allowed === [] ? '404' : '405 ' . implode(',', array_unique($allowed));
    }

    private static function indexed(Router $router, string $method, string $uri): string
    {
        $request = new Request($method, $uri);
        $route   = $router->match($request);
        if ($route !== null) {
            return "{$route['method']} {$route['uri']}";
        }

        try {
            $router->handle($request);
        } catch (MethodNotAllowedException $e) {
            return '405 ' . implode(',', $e->getAllowedMethods());
        } catch (RouteNotFoundException) {
            return '404';
        }

        return 'handled';
    }

    /** Random overlapping route tables: same answer as testing every route in order. */
    public function test_same_answer_as_testing_every_route(): void
    {
        mt_srand(20261228);
        $segments = ['a', 'b', 'v1.0', 'a-b', '{x}', '{y}', 'p-{z}', '{w}.json'];
        $real     = ['a', 'b', 'v1.0', 'a-b', 'p-7', 'q.json', 'v1X0', '{x}', ''];
        $verbs    = ['GET', 'POST', 'DELETE', 'ANY'];
        $checked  = [];

        for ($table = 0; $table < 400; $table++) {
            $router = new Router();
            $routes = [];
            for ($i = mt_rand(1, 25); $i > 0; $i--) {
                $parts = array_unique(array_map(fn () => $segments[array_rand($segments)], range(1, mt_rand(1, 4))));
                $uri   = mt_rand(0, 12) === 0 ? '/' : '/' . implode('/', $parts);
                $verb  = $verbs[mt_rand(0, 3)];
                $router->addRoute($verb, $uri, fn () => 'x');
                $routes[] = [$verb, $uri];
            }

            for ($i = 0; $i < 25; $i++) {
                $uri    = '/' . implode('/', array_map(fn () => $real[array_rand($real)], range(1, mt_rand(1, 5))));
                $method = ['GET', 'HEAD', 'POST', 'DELETE'][mt_rand(0, 3)];
                $answer = self::linear($routes, $method, $uri);
                $this->assertSame($answer, self::indexed($router, $method, $uri), "{$method} {$uri} in " . json_encode($routes));
                $checked[substr($answer, 0, 3)] = ($checked[substr($answer, 0, 3)] ?? 0) + 1;
            }
        }

        foreach (['GET', 'ANY', '404', '405'] as $kind) {
            $this->assertGreaterThan(100, $checked[$kind] ?? 0, "too few {$kind} answers to prove anything");
        }
    }

    public function test_only_routes_that_can_match_are_candidates(): void
    {
        $routes = [];
        for ($i = 0; $i < 500; $i++) {
            $routes[] = ['uri' => "/admin/r{$i}/{id}"];
            $routes[] = ['uri' => "/admin/r{$i}"];
        }
        $index = RouteIndex::build($routes);

        $this->assertSame([998], RouteIndex::candidates($index, '/admin/r499/5'));
        $this->assertSame([999], RouteIndex::candidates($index, '/admin/r499'));
        $this->assertSame([], RouteIndex::candidates($index, '/admin/nope/5'));
    }

    public function test_a_route_added_after_a_match_is_found(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/a', fn () => 'a');
        $this->assertNull($router->match(new Request('GET', '/b/1')));

        $router->addRoute('GET', '/b/{id}', fn () => 'b');
        $this->assertSame('/b/{id}', $router->match(new Request('GET', '/b/1'))['uri'] ?? null);
    }

    public function test_route_cache_stores_the_index_and_older_caches_still_load(): void
    {
        $file   = sys_get_temp_dir() . '/luany-index-' . bin2hex(random_bytes(4)) . '.php';
        $router = new Router();
        $router->addRoute('GET', '/posts/new', ['PostController', 'create']);
        $router->addRoute('GET', '/posts/{id}', ['PostController', 'show']);

        try {
            $router->saveToCache($file);
            $data = include $file;
            $this->assertSame(RouteIndex::build($router->getRoutes()), $data['index']);

            unset($data['index']);
            foreach ([null, $data] as $old) {
                if ($old !== null) {
                    file_put_contents($file, '<?php return ' . var_export($old, true) . ';');
                }
                $cached = new Router();
                $this->assertTrue($cached->loadFromCache($file));
                $this->assertSame('/posts/new', $cached->match(new Request('GET', '/posts/new'))['uri'] ?? null);
                $this->assertSame('/posts/{id}', $cached->match(new Request('GET', '/posts/7'))['uri'] ?? null);
            }
        } finally {
            @unlink($file);
        }
    }
}
