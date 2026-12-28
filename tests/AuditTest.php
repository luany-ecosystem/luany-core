<?php

namespace Luany\Core\Tests;

use Luany\Core\Exceptions\RouteNotFoundException;
use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Core\Psr\PsrConverter;
use Luany\Core\RateLimit\FileRateLimiter;
use Luany\Core\RateLimit\InMemoryRateLimiter;
use Luany\Core\Routing\Route;
use Luany\Core\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** One test per defect found by the audit of 2026-12-28. */
class AuditTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $server;
    /** @var array<string, mixed> */
    private array $post;

    protected function setUp(): void
    {
        [$this->server, $this->post] = [$_SERVER, $_POST];
    }

    protected function tearDown(): void
    {
        [$_SERVER, $_POST] = [$this->server, $this->post];
        Request::setTrustedProxies([]);
        InMemoryRateLimiter::flush();
    }

    /** @return list<array{string, string}> */
    public static function targets(): array
    {
        return [
            ['/x:80', '/x:80'], ['/time/12:30?a=1', '/time/12:30'], ['/s/2026-12-28T09:15', '/s/2026-12-28T09:15'],
            ['//admin/users', '/admin/users'], ['///a', '/a'], ['/a/?q=//b', '/a'], ['/', '/'], ['', '/'], ['?x=1', '/'],
            ['http://site.test/a/b?c', '/a/b'], ['/%61dmin', '/admin'], ['/a%2Fb/%C3%A9', '/a%2Fb/%C3%A9'], ['/a%20b', '/a%20b'],
        ];
    }

    #[DataProvider('targets')]
    public function test_the_path_of_the_request(string $target, string $path): void
    {
        $_SERVER['REQUEST_URI'] = $target;
        $_SERVER['SCRIPT_NAME'] = '/index.php';

        $this->assertSame($path, Request::fromGlobals()->uri());
    }

    public function test_an_array_as_method_override_is_ignored(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['_method' => ['PUT']];
        $this->assertSame('POST', Request::fromGlobals()->method());

        $_POST = ['_method' => 'put'];
        $this->assertSame('PUT', Request::fromGlobals()->method());
    }

    public function test_parameters_and_static_segments_are_decoded(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/tags/{tag}', fn (Request $r, string $tag) => $tag)->name('tag');
        $router->addRoute('GET', '/sobre-nós', fn () => 'nós');
        $get = fn (string $uri) => $router->handle(new Request('GET', $uri))->getBody();

        $this->assertSame('São Tomé', $get((string) $router->getNamedRoute('tag', ['tag' => 'São Tomé'])));
        $this->assertSame('nós', $get('/sobre-n%C3%B3s'));
        $this->assertSame('100%', $get('/tags/100%25'));
        $this->assertSame('..%2F..%2Fetc', $get('/tags/..%2F..%2Fetc'), 'an encoded slash never becomes one');
        $this->assertSame('a%00b', $get('/tags/a%00b'));
        $this->assertSame('%E9', $get('/tags/%E9'), 'invalid UTF-8 is left as sent');
    }

    public function test_the_same_parameter_twice_is_refused_and_nested_resources_can_name_theirs(): void
    {
        Route::setRouter($router = new Router());
        try {
            Route::resource('posts/{post}/comments', 'C', ['parameter' => 'comment']);
            $this->assertSame('/posts/{post}/comments/{comment}/edit', $router->match(new Request('GET', '/posts/1/comments/2/edit'))['uri'] ?? null);

            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('same parameter name twice');
            Route::resource('posts/{id}/comments', 'C');
        } finally {
            Route::setRouter(new Router());
        }
    }

    public function test_a_view_route_with_a_closure_in_its_data_is_not_cached(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/v', new \Luany\Core\Routing\ViewAction('v', ['f' => fn () => 1]));
        $file = sys_get_temp_dir() . '/luany-audit-routes.php';

        $this->expectException(\RuntimeException::class);
        $router->saveToCache($file);
    }

    public function test_around_action_runs_inside_the_middleware(): void
    {
        $router = new Router();
        $log    = [];
        $router->addRoute('GET', '/a', function () use (&$log) { $log[] = 'action'; return 'x'; })
            ->middleware(new class ($log) implements \Luany\Core\Middleware\MiddlewareInterface {
                public function __construct(private array &$log) {}
                public function handle(Request $request, callable $next): Response
                {
                    $this->log[] = 'before';
                    $response = $next($request);
                    $this->log[] = 'after';

                    return $response;
                }
            });
        $router->aroundAction(function (Request $request, \Closure $action) use (&$log): Response {
            $log[] = 'around ' . $request->attribute('route')['uri'];

            return $action()->header('X-Around', '1');
        });

        $this->assertSame('1', $router->handle(new Request('GET', '/a'))->getHeaders()['X-Around'] ?? null);
        $this->assertSame(['before', 'around /a', 'action', 'after'], $log);
    }

    public function test_reads_of_the_visitor_are_noted_only_when_asked(): void
    {
        $request = new Request('GET', '/', [], [], [], ['X-A' => '1'], ['REMOTE_ADDR' => '1.1.1.1'], ['theme' => 'dark']);
        $request->cookie('theme');
        $this->assertSame([], $request->reads());

        $request->trackReads();
        $request->expectsJson();
        $request->isSecure();
        $this->assertSame([], $request->reads(), 'already part of what a page varies by');

        $request->cookie('theme');
        $request->hasCookie('other');
        $request->header('x_a');
        $request->server('HTTP_USER_AGENT');
        $request->userAgent();
        $request->ip();
        $request->cookies();
        $this->assertSame(['cookie:theme', 'cookie:other', 'header:x-a', 'header:user-agent', 'ip', 'cookie:*'], $request->reads());
    }

    public function test_vary_is_checked_and_stored(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/a', fn () => '')->cache(60, vary: ['cookie:currency']);
        $this->assertSame(['cookie:currency'], $router->match(new Request('GET', '/a'))['cache']['vary'] ?? null);

        $this->expectException(\InvalidArgumentException::class);
        $router->addRoute('GET', '/b', fn () => '')->cache(60, vary: ['currency']);
    }

    public function test_json_types_and_malformed_json(): void
    {
        foreach (['application/json', 'Application/JSON; charset=utf-8', 'application/vnd.api+json'] as $type) {
            $this->assertTrue(Request::isJson($type), $type);
        }
        $this->assertFalse(Request::isJson('text/jsonish'));
        $this->assertSame([['a' => 1], false], Request::decodeJson('{"a":1}'));
        $this->assertSame([[], true], Request::decodeJson('{"a":'));
        $this->assertSame([[], false], Request::decodeJson(''));

        $request = (new Request('POST', '/', headers: ['Content-Type' => 'application/json']))->setRawBody('{"a":');
        $this->assertTrue($request->hasMalformedJson());
        $this->assertSame('{"a":', $request->rawBody());
    }

    public function test_a_psr15_round_trip_keeps_the_request(): void
    {
        $photos  = ['name' => ['a.png'], 'type' => ['image/png'], 'tmp_name' => ['/tmp/x'], 'error' => [0], 'size' => [1]];
        $request = (new Request('POST', '/a', [], ['é' => '/'], ['photos' => $photos], ['Content-Type' => 'application/json'], ['HTTP_HOST' => 'x.test']))
            ->setRawBody('{"é":"/"}');
        $request->setAttribute('route', ['uri' => '/a']);

        $psr = PsrConverter::toPsrRequest($request);
        $this->assertSame('{"é":"/"}', (string) $psr->getBody());

        $back = PsrConverter::fromPsrRequest($psr->withAttribute('user', 7));
        $this->assertSame(['uri' => '/a'], $back->attribute('route'));
        $this->assertSame(7, $back->attribute('user'));
        $this->assertSame($photos, $back->files()['photos'] ?? null);
        $this->assertTrue($back->hasFile('photos'));
        $this->assertSame('{"é":"/"}', $back->rawBody());

        $form = PsrConverter::fromPsrRequest($psr->withoutAttribute('luany.request')->withParsedBody(['_method' => 'DELETE']));
        $this->assertSame('DELETE', $form->method());
    }

    public function test_proxies(): void
    {
        $ip = fn (string $remote, string $forwarded) => (new Request('GET', '/', server: ['REMOTE_ADDR' => $remote, 'HTTP_X_FORWARDED_FOR' => $forwarded]))->ip();

        Request::setTrustedProxies(['10.0.0.0/', '10.0.0.0/x']);
        $this->assertSame('8.8.8.8', $ip('8.8.8.8', '1.2.3.4'), 'a malformed range trusts nobody');

        Request::setTrustedProxies(['127.0.0.1']);
        $this->assertSame('1.2.3.4', $ip('127.0.0.1', '1.2.3.4:5555'));
        $this->assertSame('2001:db8::1', $ip('::ffff:127.0.0.1', '[2001:db8::1]:443'));
    }

    public function test_small_ones(): void
    {
        $this->assertSame([5 => 'five'], (new Request('GET', '/', ['5' => 'five']))->only(['5']));
        $this->assertSame('application/problem+json', Response::json([], 400, ['content-type' => 'application/problem+json'])->getHeaders()['content-type'] ?? null);
        $this->assertCount(1, Response::json([], 400, ['content-type' => 'application/problem+json'])->getHeaders());

        $this->expectException(\InvalidArgumentException::class);
        Response::make('')->cookie('a', 'b', path: '/; Domain=evil.test');
    }

    public function test_rate_limiters_forget_windows_that_ended(): void
    {
        $dir = sys_get_temp_dir() . '/luany-rl-' . bin2hex(random_bytes(4));
        $limiter = new FileRateLimiter($dir);
        $limiter->attempt('live', 5, 60);
        file_put_contents($dir . '/rl_old.json', json_encode(['hits' => 3, 'resetsAt' => time() - 7200]));
        try {
            $this->assertSame(1, $limiter->prune());
            $this->assertSame(4, $limiter->remaining('live', 5));
        } finally {
            $limiter->flush();
            rmdir($dir);
        }

        $memory = new InMemoryRateLimiter();
        $memory->attempt('live', 5, 60);
        for ($i = 0; $i < 3000; $i++) {
            $memory->attempt("k{$i}", 5, -1);
        }
        $this->assertLessThan(1100, count((new \ReflectionProperty($memory, 'store'))->getValue()));
        $this->assertSame(4, $memory->remaining('live', 5));
    }

    public function test_a_line_break_at_the_end_of_the_path_matches_no_literal_segment(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/p/{id}/edit', fn () => 'edit');
        $this->assertSame('edit', $router->handle(new Request('GET', '/p/1/edit'))->getBody());

        $this->expectException(RouteNotFoundException::class);
        $router->handle(new Request('GET', '/p/1/edit%0A'));
    }

    public function test_reads_of_attributes_and_of_the_applications_middleware_are_noted(): void
    {
        $request = new Request('GET', '/', cookies: ['a' => '1'], server: ['REMOTE_ADDR' => '1.1.1.1']);
        $request->trackReads();
        $seen = null;
        $reader = new class implements \Luany\Core\Middleware\MiddlewareInterface {
            public function handle(Request $request, callable $next): Response
            {
                $request->setAttribute('a', $request->cookie('a'));

                return $next($request);
            }
        };
        (new \Luany\Core\Middleware\Pipeline())->send($request)
            ->through([new \Luany\Core\Middleware\RateLimitMiddleware(new InMemoryRateLimiter()), $reader])
            ->then(function (Request $request) use (&$seen): Response {
                $seen = $request->reads();
                $request->trackReads();
                $request->attribute('a');
                $request->attributes();

                return Response::make('');
            });

        $this->assertSame(['cookie:a'], $seen, 'the address read by the rate limiter is not counted');
        $this->assertSame(['attribute:a', 'attribute:*'], $request->reads());
    }
}
