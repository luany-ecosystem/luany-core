<?php

namespace Luany\Core\Http;

/**
 * A response whose body is a file, sent in pieces: a file of any size takes the
 * same memory. Made with Response::file() and Response::download().
 *
 * prepare() makes it answer what the request asked for: a part of the file
 * (Range: seeking in a video, resuming a download), nothing if the browser has
 * it already (304), or only the headers (HEAD). luany/framework calls it.
 */
final class FileResponse extends Response
{
    private const CHUNK = 65536;

    /** @var resource */
    private $stream;

    /** The part to send. */
    private int $offset = 0;
    private ?int $length = null;

    private readonly ?int $size;

    /**
     * @param string|resource       $file a path, or a stream open for reading
     * @param array<string, string> $headers
     */
    public function __construct(mixed $file, array $headers = [])
    {
        if (is_string($file)) {
            // fopen() would also take a URL, and opens a directory.
            $stream = !str_contains($file, '://') && is_file($file) ? @fopen($file, 'rb') : false;
            if ($stream === false) {
                throw new \RuntimeException("File [{$file}] cannot be read.");
            }
            $file = $stream;
        }
        if (!is_resource($file)) {
            throw new \InvalidArgumentException('A file response needs a path or an open stream.');
        }
        $this->stream = $file;

        $stat       = @fstat($file) ?: [];
        $seekable   = stream_get_meta_data($file)['seekable'];
        $this->size = $seekable && isset($stat['size']) ? (int) $stat['size'] : null;

        $defaults = ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff'];
        if ($this->size !== null) {
            $defaults += ['Content-Length' => (string) $this->size, 'Accept-Ranges' => 'bytes'];
            if (($stat['mtime'] ?? 0) > 0) {
                $defaults += [
                    'Last-Modified' => gmdate('D, d M Y H:i:s', (int) $stat['mtime']) . ' GMT',
                    'ETag'          => sprintf('"%x-%x"', $stat['mtime'], $this->size),
                ];
            }
        }
        foreach (array_keys($headers) as $name) {
            foreach (array_keys($defaults) as $default) {
                if (strcasecmp((string) $name, $default) === 0) {
                    unset($defaults[$default]);
                }
            }
        }
        parent::__construct('', 200, $defaults + $headers);
    }

    public function __destruct()
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    public function prepare(Request $request): self
    {
        if ($this->getStatusCode() !== 200) {
            return $this;
        }
        $headers  = array_change_key_case($this->getHeaders());
        $etag     = $headers['etag'] ?? null;
        $modified = isset($headers['last-modified']) ? strtotime($headers['last-modified']) : false;

        if (in_array($request->method(), ['GET', 'HEAD'], true) && $this->isKnown($request, $etag, $modified)) {
            $this->withoutHeader('Content-Length')->status(304);
            $this->length = 0;

            return $this;
        }

        $range = (string) $request->header('Range', '');
        $since = (string) $request->header('If-Range', '');
        // A part of an older version must not be joined to this one.
        if ($since !== '' && $since !== $etag && ($modified === false || strtotime($since) !== $modified)) {
            $range = '';
        }
        // Several ranges at once are not supported: the whole file is a valid answer.
        if ($this->size !== null && $request->method() === 'GET' && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m) === 1 && $m[1] . $m[2] !== '') {
            $this->part($m[1], $m[2], $this->size);
        }
        if ($request->method() === 'HEAD') {
            $this->length = 0;
        }

        return $this;
    }

    /** The whole body in memory: for tests and PSR-7. */
    public function getBody(): string
    {
        $this->rewind();
        $body = $this->length === 0 ? '' : stream_get_contents($this->stream, $this->length ?? -1);

        return $body === false ? '' : $body;
    }

    /** Only '' is accepted: the headers without the file, as the router answers HEAD. */
    public function body(string $body): Response
    {
        if ($body === '') {
            $this->length = 0;

            return $this;
        }
        throw new \LogicException('The body of a file response is the file: return another response instead.');
    }

    protected function sendBody(): void
    {
        $this->rewind();
        $left = $this->length;
        while ($left !== 0 && !feof($this->stream)) {
            $chunk = fread($this->stream, min(self::CHUNK, $left ?? self::CHUNK));
            if ($chunk === false || $chunk === '') {
                break;
            }
            echo $chunk;
            flush();
            if (connection_aborted() === 1) {
                break;
            }
            $left = $left === null ? null : $left - strlen($chunk);
        }
    }

    private function rewind(): void
    {
        if ($this->size !== null) {
            fseek($this->stream, $this->offset);
        }
    }

    private function part(string $from, string $to, int $size): void
    {
        // "-500": the last 500 bytes.
        [$first, $last] = $from === '' ? [max(0, $size - (int) $to), $size - 1] : [(int) $from, $to === '' ? $size - 1 : min((int) $to, $size - 1)];
        if ($first >= $size || $first > $last) {
            if ($from !== '' && $to !== '' && (int) $from > (int) $to) {
                return; // not a valid range: ignored
            }
            $this->status(416)->header('Content-Range', "bytes */{$size}");
            $this->withoutHeader('Content-Length');
            $this->length = 0;

            return;
        }
        $this->offset = $first;
        $this->length = $last - $first + 1;
        $this->withoutHeader('Content-Length');
        $this->status(206)->header('Content-Range', "bytes {$first}-{$last}/{$size}")->header('Content-Length', (string) $this->length);
    }

    private function isKnown(Request $request, ?string $etag, int|false $modified): bool
    {
        $known = (string) $request->header('If-None-Match', '');
        if ($known !== '') {
            $tags = array_map(static fn (string $tag): string => (string) preg_replace('/^W\//', '', trim($tag)), explode(',', $known));

            return $known === '*' || ($etag !== null && in_array($etag, $tags, true));
        }
        $since = strtotime((string) $request->header('If-Modified-Since', ''));

        return $since !== false && $modified !== false && $modified <= $since;
    }
}
