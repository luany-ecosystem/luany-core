<?php

namespace Luany\Core\Tests;

use PHPUnit\Framework\TestCase;

/** What reaches the client, through PHP's own web server. */
final class SendStatusTest extends TestCase
{
    public function test_the_status_is_the_one_it_was_given(): void
    {
        $router = tempnam(sys_get_temp_dir(), 'luany_send_');
        $this->assertIsString($router);
        file_put_contents($router, '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
            . '(new Luany\Core\Http\Response("body", (int) $_GET["status"]))->header($_GET["name"], "/x")->header("X-Last", "1")->send();');

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $server = proc_open([PHP_BINARY, '-S', $address, $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertIsResource($server);
        try {
            for ($i = 0; $i < 100 && !($up = @fsockopen('tcp://' . $address)); $i++) {
                usleep(50000);
            }
            $context = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0]]);
            foreach ([['WWW-Authenticate', 403], ['WWW-Authenticate', 401], ['WWW-Authenticate', 200], ['Location', 202], ['Location', 201], ['Location', 303], ['Location', 200, 302], ['X-Other', 404]] as $case) {
                [$name, $status] = $case;
                $this->assertSame('body', file_get_contents("http://{$address}/?status={$status}&name={$name}", false, $context));
                /** @var list<string> $http_response_header */
                $this->assertStringContainsString(' ' . ($case[2] ?? $status) . ' ', $http_response_header[0] . ' ', $name);
                $this->assertContains("{$name}: /x", $http_response_header);
            }
        } finally {
            proc_terminate($server);
            proc_close($server);
            unlink($router);
        }
    }
}
