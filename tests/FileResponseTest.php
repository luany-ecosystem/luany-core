<?php

namespace Luany\Core\Tests;

use Luany\Core\Http\FileResponse;
use Luany\Core\Http\Request;
use Luany\Core\Http\Response;
use Luany\Core\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileResponseTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/luany_file_' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($this->file, '0123456789');
        touch($this->file, 1_700_000_000);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    /** @param array<string, string> $headers */
    private function ask(array $headers = [], string $method = 'GET'): FileResponse
    {
        return Response::file($this->file, ['content-type' => 'text/plain'])->prepare(new Request($method, '/f', headers: $headers));
    }

    private static function sent(Response $response): string
    {
        ob_start();
        $response->send();

        return (string) ob_get_clean();
    }

    public function test_a_whole_file(): void
    {
        $response = $this->ask();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('0123456789', $response->getBody());
        $this->assertSame('0123456789', self::sent($response));
        $headers = $response->getHeaders();
        $this->assertSame('text/plain', $headers['content-type']);
        $this->assertArrayNotHasKey('Content-Type', $headers);
        $this->assertSame('10', $headers['Content-Length']);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame('', self::sent($this->ask([], 'HEAD')));
        $this->assertSame('10', $this->ask([], 'HEAD')->getHeaders()['Content-Length']);
    }

    public function test_head_through_the_router(): void
    {
        $router = new Router();
        $router->addRoute('GET', '/f', fn () => Response::file($this->file));
        $response = $router->handle($request = new Request('HEAD', '/f'));
        $this->assertInstanceOf(FileResponse::class, $response);
        foreach ([$response, $response->prepare($request)] as $answer) {
            $this->assertSame(200, $answer->getStatusCode());
            $this->assertSame('10', $answer->getHeaders()['Content-Length']);
            $this->assertSame('', self::sent($answer));
        }

        $this->expectException(\LogicException::class);
        $response->body('text');
    }

    /** @return array<string, array{string, int, string, ?string}> */
    public static function ranges(): array
    {
        return [
            'first'        => ['bytes=0-3', 206, '0123', 'bytes 0-3/10'],
            'to the end'   => ['bytes=7-', 206, '789', 'bytes 7-9/10'],
            'last'         => ['bytes=-2', 206, '89', 'bytes 8-9/10'],
            'too long'     => ['bytes=8-99999999999999999999', 206, '89', 'bytes 8-9/10'],
            'longer tail'  => ['bytes=-50', 206, '0123456789', 'bytes 0-9/10'],
            'after it'     => ['bytes=10-', 416, '', 'bytes */10'],
            'none'         => ['bytes=-0', 416, '', 'bytes */10'],
            'backwards'    => ['bytes=5-2', 200, '0123456789', null],
            'several'      => ['bytes=0-1,4-5', 200, '0123456789', null],
            'other unit'   => ['lines=1-2', 200, '0123456789', null],
            'empty'        => ['bytes=-', 200, '0123456789', null],
        ];
    }

    #[DataProvider('ranges')]
    public function test_a_part_of_it(string $range, int $status, string $body, ?string $contentRange): void
    {
        $response = $this->ask(['Range' => $range]);
        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame($body, $response->getBody());
        $this->assertSame($body, self::sent($response));
        $this->assertSame($contentRange, $response->getHeaders()['Content-Range'] ?? null);
        if ($status !== 416) {
            $this->assertSame((string) strlen($body), $response->getHeaders()['Content-Length']);
        }
    }

    public function test_what_the_browser_has_is_not_sent_again(): void
    {
        $headers = $this->ask()->getHeaders();
        foreach ([['If-None-Match' => $headers['ETag']], ['If-None-Match' => '"x", W/' . $headers['ETag']], ['If-Modified-Since' => $headers['Last-Modified']]] as $known) {
            $this->assertSame(304, $this->ask($known)->getStatusCode());
            $this->assertSame('', self::sent($this->ask($known)));
        }
        $this->assertSame(200, $this->ask(['If-None-Match' => '"old"', 'If-Modified-Since' => $headers['Last-Modified']])->getStatusCode());
        $this->assertSame(206, $this->ask(['Range' => 'bytes=1-', 'If-Range' => $headers['ETag']])->getStatusCode());
        $this->assertSame(200, $this->ask(['Range' => 'bytes=1-', 'If-Range' => '"old"'])->getStatusCode());
    }

    public function test_a_download_keeps_its_name(): void
    {
        $name = fn (string $name): string => Response::download($this->file, $name)->getHeaders()['Content-Disposition'];
        $this->assertSame('attachment; filename="report.pdf"', $name('report.pdf'));
        $this->assertSame("attachment; filename=\"relat_rio.pdf\"; filename*=UTF-8''relat%C3%B3rio.pdf", $name('relatório.pdf'));
        $this->assertStringNotContainsString("\n", $name("a\r\nSet-Cookie: x"));
        $this->assertStringNotContainsString('"; x', $name('a"; x="b'));
        $this->assertSame('attachment; filename="' . basename($this->file) . '"', Response::download($this->file)->getHeaders()['Content-Disposition']);
    }

    public function test_a_stream_without_a_known_size(): void
    {
        $process = popen('printf hello', 'r');
        $this->assertIsResource($process);
        $response = Response::file($process)->prepare(new Request('GET', '/', headers: ['Range' => 'bytes=0-1']));
        $this->assertArrayNotHasKey('Content-Length', $response->getHeaders());
        $this->assertSame('hello', self::sent($response));
    }

    public function test_only_files_are_opened(): void
    {
        foreach ([$this->file . '.missing', sys_get_temp_dir(), 'http://127.0.0.1/x', 'php://filter/resource=' . $this->file] as $file) {
            try {
                Response::file($file);
                $this->fail($file);
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('cannot be read', $e->getMessage());
            }
        }
    }

    public function test_a_large_file_does_not_fill_the_memory(): void
    {
        $handle = fopen($this->file, 'wb');
        $this->assertIsResource($handle);
        ftruncate($handle, 300 * 1024 * 1024);
        fclose($handle);

        $code = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . '; \Luany\Core\Http\Response::file($argv[1])->send(); fwrite(STDERR, (string) memory_get_peak_usage(true));';
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=32M', '-r', $code, $this->file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $sent = 0;
        while (!feof($pipes[1])) {
            $sent += strlen((string) fread($pipes[1], 1 << 20));
        }
        $this->assertSame(300 * 1024 * 1024, $sent);
        $this->assertLessThan(16 * 1024 * 1024, (int) stream_get_contents($pipes[2]));
        proc_close($process);
    }
}
