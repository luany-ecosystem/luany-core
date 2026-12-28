<?php

namespace Luany\Core\Http;

/**
 * Request
 *
 * Encapsulates the current HTTP request.
 * Reads from $_SERVER, $_GET, $_POST, $_FILES and php://input.
 *
 * Lifecycle: one instance is created at bootstrap and passed
 * through the middleware pipeline and into the route action.
 */
class Request
{
    private string $method;
    private string $uri;
    /** @var array<string, mixed> */
    private array $query;
    /** @var array<string, mixed> */
    private array $body;
    /** @var array<string, mixed> */
    private array $files;
    /** @var array<string, string> */
    private array $headers;
    /** @var array<string, mixed> */
    private array $server;
    /** @var array<string, mixed> */
    private array $cookies;
    /** @var array<string, mixed> Values attached while the request is handled (e.g. the matched route) */
    private array $attributes = [];
    /** The body as it was sent; null: not known (the request was built by hand) */
    private ?string $rawBody = null;
    private bool $malformedJson = false;
    /** @var array<string, true>|null What was read about the visitor since trackReads(); null: not tracking */
    private ?array $reads = null;

    /** Reads are not noted for now (see pauseReads()) */
    private bool $readsPaused = false;

    /** @var array<int, string> Trusted proxy IPs / CIDR ranges (IPv4 or IPv6) */
    private static array $trustedProxies = [];

    /**
     * @param array<string, mixed>  $query
     * @param array<string, mixed>  $body
     * @param array<string, mixed>  $files
     * @param array<string, string> $headers
     * @param array<string, mixed>  $server
     * @param array<string, mixed>  $cookies
     */
    public function __construct(
        string $method,
        string $uri,
        array  $query   = [],
        array  $body    = [],
        array  $files   = [],
        array  $headers = [],
        array  $server  = [],
        array  $cookies = []
    ) {
        $this->method  = strtoupper($method);
        $this->uri     = $uri;
        $this->query   = $query;
        $this->body    = $body;
        $this->files   = $files;
        $this->headers = $headers;
        $this->server  = $server;
        $this->cookies = $cookies;
    }

    // ── Factory ────────────────────────────────────────────────────────────────

    /**
     * Create a Request from PHP globals.
     */
    public static function fromGlobals(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        // Method override via hidden _method field (for HTML forms)
        $sent   = $method;
        $method = self::overriddenMethod($method, $_POST);

        $uri = self::normalisePath((string) ($_SERVER['REQUEST_URI'] ?? '/'));
        $uri = '/' . trim(self::stripBasePath($uri, (string) ($_SERVER['SCRIPT_NAME'] ?? '')), '/');

        $body  = $_POST;
        $files = $_FILES;
        $type  = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
        $malformed = false;

        if (self::isJson($type)) {
            [$body, $malformed] = self::decodeJson((string) file_get_contents('php://input'));
        } elseif (in_array($sent, ['PUT', 'PATCH', 'DELETE'], true)) {
            // PHP only fills $_POST and $_FILES for POST.
            if (stripos($type, 'application/x-www-form-urlencoded') === 0) {
                parse_str((string) file_get_contents('php://input'), $body);
            } elseif (stripos($type, 'multipart/form-data') === 0 && function_exists('request_parse_body')) {
                try {
                    [$body, $files] = request_parse_body(); // PHP 8.4+
                } catch (\Throwable) {
                    // malformed or too large: no fields, as for a POST
                }
            }
        }

        $request = new self(
            method:  $method,
            uri:     $uri,
            query:   $_GET,
            body:    $body,
            files:   $files,
            headers: self::parseHeaders(),
            server:  $_SERVER,
            cookies: $_COOKIE,
        );
        $request->malformedJson = $malformed;

        return $request;
    }

    /**
     * The method a form asks for with its hidden _method field.
     *
     * @internal shared with Psr\PsrConverter
     * @param array<int|string, mixed> $body
     */
    public static function overriddenMethod(string $method, array $body): string
    {
        $method   = strtoupper($method);
        $override = $body['_method'] ?? null;
        if ($method !== 'POST' || !is_string($override)) {
            return $method;
        }

        $override = strtoupper($override);

        return in_array($override, ['PUT', 'PATCH', 'DELETE'], true) ? $override : $method;
    }

    /**
     * The path of a request target: "/a/b?c" → "/a/b".
     *
     * Not parse_url(), which fails on "/time/12:30" and reads the first
     * segment of "//admin/users" as a host. Percent-encoded letters, digits
     * and -._~ are decoded, as they mean the same (RFC 3986 §6.2.2.2), so
     * "/%61dmin" is "/admin" for every path check; the rest stays encoded.
     *
     * @internal shared with Psr\PsrConverter
     */
    public static function normalisePath(string $target): string
    {
        $path = substr($target, 0, strcspn($target, '?#'));
        $path = (string) preg_replace('#^[a-z][a-z0-9+.-]*://[^/]*#i', '', $path); // absolute form
        $path = (string) preg_replace_callback(
            '/%(?:2D|2E|3\d|[46][1-9A-F]|[57][0-9A]|5F|7E)/i',
            static fn (array $m): string => rawurldecode($m[0]),
            $path
        );

        return '/' . trim($path, '/');
    }

    /** @internal shared with Psr\PsrConverter */
    public static function isJson(string $contentType): bool
    {
        return preg_match('#^\s*[\w.+-]+/(?:[\w.-]+\+)?json\s*(?:;|$)#i', $contentType) === 1;
    }

    /**
     * @internal shared with Psr\PsrConverter
     * @return array{0: array<int|string, mixed>, 1: bool} the fields, and whether the JSON was malformed
     */
    public static function decodeJson(string $raw): array
    {
        if (trim($raw) === '') {
            return [[], false];
        }
        $decoded = json_decode($raw, true);

        return [is_array($decoded) ? $decoded : [], json_last_error() !== JSON_ERROR_NONE];
    }

    /**
     * The body exactly as it was sent, e.g. to check the signature of a webhook.
     * Empty for multipart forms: PHP does not keep them.
     */
    public function rawBody(): string
    {
        return $this->rawBody ?? (string) file_get_contents('php://input');
    }

    /** @return $this */
    public function setRawBody(string $body): self
    {
        $this->rawBody       = $body;
        $this->malformedJson = self::isJson((string) $this->findHeader('Content-Type', '')) && self::decodeJson($body)[1];

        return $this;
    }

    /** Whether the client said it sent JSON and it cannot be decoded (body() is empty then). */
    public function hasMalformedJson(): bool
    {
        return $this->malformedJson;
    }

    // ── What a page read about its visitor ────────────────────────────────────

    /**
     * Note, from now on, which cookies, headers and attributes are read. The
     * page cache uses it: a page that read something only this visitor has
     * cannot be shared.
     */
    public function trackReads(): void
    {
        $this->reads       = [];
        $this->readsPaused = false;
    }

    public function isTrackingReads(): bool
    {
        return $this->reads !== null;
    }

    /**
     * Stop noting reads for a while, or go on. The pipeline does it around
     * Luany's own middleware, which passes nothing it read on to the page.
     */
    public function pauseReads(bool $paused): void
    {
        $this->readsPaused = $paused;
    }

    /**
     * What was read since trackReads(): "cookie:theme", "header:user-agent",
     * "attribute:currency", "ip"; "cookie:*", "header:*", "server:*" or
     * "attribute:*" when everything was.
     *
     * @return list<string>
     */
    public function reads(): array
    {
        return array_keys($this->reads ?? []);
    }

    private function noteRead(string $what): void
    {
        if ($this->reads !== null && !$this->readsPaused) {
            $this->reads[$what] = true;
        }
    }

    // ── Method & URI ───────────────────────────────────────────────────────────

    public function method(): string
    {
        return $this->method;
    }

    public function uri(): string
    {
        return $this->uri;
    }

    public function isMethod(string $method): bool
    {
        return $this->method === strtoupper($method);
    }

    public function isGet(): bool    { return $this->method === 'GET'; }
    public function isPost(): bool   { return $this->method === 'POST'; }
    public function isPut(): bool    { return $this->method === 'PUT'; }
    public function isPatch(): bool  { return $this->method === 'PATCH'; }
    public function isDelete(): bool { return $this->method === 'DELETE'; }
    public function isAjax(): bool
    {
        $this->noteRead('header:x-requested-with');

        return $this->isXmlHttpRequest();
    }

    public function expectsJson(): bool
    {
        $accept = $this->headers['Accept'] ?? '';
        return str_contains($accept, 'application/json') || $this->isXmlHttpRequest();
    }

    private function isXmlHttpRequest(): bool
    {
        return ($this->headers['X-Requested-With'] ?? '') === 'XMLHttpRequest';
    }

    // ── Input ─────────────────────────────────────────────────────────────────

    /**
     * Get a value from query string, body, or both.
     */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function post(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $default;
    }

    /**
     * Get all input (query + body merged).
     */
    /** @return array<string, mixed> */
    public function all(): array
    {
        return array_replace($this->query, $this->body); // keeps numeric names
    }

    /**
     * Get the parsed request body (POST fields or decoded JSON).
     *
     * Alias for all() restricted to body fields only — does not include
     * query-string values. Preferred when validating form/JSON submissions:
     *
     *   $data = validate($request->body(), ['name' => 'required|string']);
     *
     * For both body + query merged, use all().
     */
    /** @return array<string, mixed> */
    public function body(): array
    {
        return $this->body;
    }

    /**
     * @param array<int, string> $keys
     * @return array<string, mixed>
     */
    public function only(array $keys): array
    {
        $all = $this->all();
        return array_intersect_key($all, array_flip($keys));
    }

    /**
     * @param array<int, string> $keys
     * @return array<string, mixed>
     */
    public function except(array $keys): array
    {
        $all = $this->all();
        return array_diff_key($all, array_flip($keys));
    }

    public function has(string $key): bool
    {
        return isset($this->body[$key]) || isset($this->query[$key]);
    }

    public function filled(string $key): bool
    {
        $value = $this->input($key);
        return $value !== null && $value !== '';
    }

    // ── Files ─────────────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null */
    public function file(string $key): ?array
    {
        return $this->files[$key] ?? null;
    }

    public function hasFile(string $key): bool
    {
        $error = $this->files[$key]['error'] ?? null;

        // name="photos[]": one error per file.
        return $error === UPLOAD_ERR_OK || (is_array($error) && in_array(UPLOAD_ERR_OK, $error, true));
    }

    // ── Headers ───────────────────────────────────────────────────────────────

    public function header(string $key, mixed $default = null): mixed
    {
        $this->noteRead('header:' . strtolower(str_replace('_', '-', $key)));

        return $this->findHeader($key, $default);
    }

    private function findHeader(string $key, mixed $default = null): mixed
    {
        // Case-insensitive lookup
        $normalized = $this->normalizeHeaderName($key);
        foreach ($this->headers as $name => $value) {
            if ($this->normalizeHeaderName($name) === $normalized) {
                return $value;
            }
        }
        return $default;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        $this->noteRead('header:*');

        return $this->headers;
    }

    /**
     * Convert to a PSR-7 server request (needs PSR-17 factories, see Psr\Psr17).
     */
    public function toPsr(): \Psr\Http\Message\ServerRequestInterface
    {
        return \Luany\Core\Psr\PsrConverter::toPsrRequest($this);
    }

    public static function fromPsr(\Psr\Http\Message\ServerRequestInterface $request): self
    {
        return \Luany\Core\Psr\PsrConverter::fromPsrRequest($request);
    }

    /** @return array<string, mixed> All query-string parameters. */
    public function queryParams(): array
    {
        return $this->query;
    }

    /** @return array<string, mixed> Uploaded files ($_FILES format). */
    public function files(): array
    {
        return $this->files;
    }

    /** @return array<string, mixed> Server parameters ($_SERVER format). */
    public function serverParams(): array
    {
        $this->noteRead('server:*');

        return $this->server;
    }

    /** @return array<string, mixed> All cookies. */
    public function cookies(): array
    {
        $this->noteRead('cookie:*');

        return $this->cookies;
    }

    // ── Server ────────────────────────────────────────────────────────────────

    public function server(string $key, mixed $default = null): mixed
    {
        if (str_starts_with($key, 'HTTP_')) {
            $this->noteRead('header:' . strtolower(str_replace('_', '-', substr($key, 5))));
        } elseif ($key === 'REMOTE_ADDR') {
            $this->noteRead('ip');
        }

        return $this->server[$key] ?? $default;
    }

    public function cookie(string $key, mixed $default = null): mixed
    {
        $this->noteRead('cookie:' . $key);

        return $this->cookies[$key] ?? $default;
    }

    /**
     * A value attached to this request while it is handled. The router sets
     * 'route' to the matched route: ['method', 'uri', 'name', 'cache'].
     */
    public function attribute(string $key, mixed $default = null): mixed
    {
        $this->noteRead('attribute:' . $key);

        return array_key_exists($key, $this->attributes) ? $this->attributes[$key] : $default;
    }

    /** @return array<string, mixed> */
    public function attributes(): array
    {
        $this->noteRead('attribute:*');

        return $this->attributes;
    }

    public function setAttribute(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function hasCookie(string $key): bool
    {
        $this->noteRead('cookie:' . $key);

        return isset($this->cookies[$key]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Client IP address.
     *
     * X-Forwarded-For is only honoured when REMOTE_ADDR is a trusted proxy
     * (see setTrustedProxies()). The chain is walked right-to-left and the
     * first address that is not itself a trusted proxy is returned, so
     * clients cannot spoof their IP by sending the header themselves.
     */
    public function ip(): string
    {
        $this->noteRead('ip');
        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');

        if (!$this->isFromTrustedProxy()) {
            return $remote;
        }

        $forwarded = (string) ($this->server['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($forwarded === '') {
            return $remote;
        }

        $chain = array_reverse(array_map('trim', explode(',', $forwarded)));

        foreach ($chain as $candidate) {
            // Some proxies add the port: "1.2.3.4:5555", "[2001:db8::1]:443".
            $candidate = (string) preg_replace(['/^(\d+\.\d+\.\d+\.\d+):\d+$/', '/^\[(.+)\](?::\d+)?$/'], '$1', $candidate);
            if (filter_var($candidate, FILTER_VALIDATE_IP) === false) {
                break; // malformed entry: stop trusting the rest of the chain
            }
            if (!self::ipMatches($candidate, self::$trustedProxies)) {
                return $candidate;
            }
        }

        return $remote;
    }

    /**
     * Whether the request arrived over HTTPS (honours X-Forwarded-Proto
     * only from trusted proxies).
     */
    public function isSecure(): bool
    {
        $https = $this->server['HTTPS'] ?? '';
        if (!empty($https) && strtolower((string) $https) !== 'off') {
            return true;
        }

        if ($this->isFromTrustedProxy()) {
            $proto = strtolower(trim(explode(',', (string) ($this->server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
            return $proto === 'https';
        }

        return false;
    }

    /**
     * Configure proxies whose X-Forwarded-* headers are trusted.
     * Accepts IPs and CIDR ranges, e.g. ['10.0.0.0/8', '127.0.0.1', '::1'].
     *
     * @param array<int, string> $proxies
     */
    public static function setTrustedProxies(array $proxies): void
    {
        self::$trustedProxies = array_values($proxies);
    }

    /** @return array<int, string> */
    public static function getTrustedProxies(): array
    {
        return self::$trustedProxies;
    }

    private function isFromTrustedProxy(): bool
    {
        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '');
        return $remote !== '' && self::ipMatches($remote, self::$trustedProxies);
    }

    /**
     * @param array<int, string> $ranges
     */
    private static function ipMatches(string $ip, array $ranges): bool
    {
        $ipBin = self::packedIp($ip);
        if ($ipBin === false) {
            return false;
        }

        foreach ($ranges as $range) {
            [$subnet, $bits] = str_contains($range, '/')
                ? explode('/', $range, 2)
                : [$range, null];

            if ($bits !== null && !ctype_digit($bits)) {
                continue; // "10.0.0.0/" must not mean "everyone"
            }

            $subnetBin = self::packedIp($subnet);
            if ($subnetBin === false || strlen($subnetBin) !== strlen($ipBin)) {
                continue;
            }

            $maxBits = strlen($ipBin) * 8;
            $bits    = $bits === null ? $maxBits : (int) $bits;
            if ($bits < 0 || $bits > $maxBits) {
                continue;
            }

            $bytes = intdiv($bits, 8);
            $rest  = $bits % 8;

            if (substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
                continue;
            }

            if ($rest === 0) {
                return true;
            }

            $mask = chr((0xFF << (8 - $rest)) & 0xFF);
            if ((($ipBin[$bytes] ?? "\0") & $mask) === (($subnetBin[$bytes] ?? "\0") & $mask)) {
                return true;
            }
        }

        return false;
    }

    /** inet_pton(), with IPv4 addresses written as IPv6 ("::ffff:127.0.0.1") as IPv4. */
    private static function packedIp(string $ip): string|false
    {
        $packed = @inet_pton($ip);

        return is_string($packed) && strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")
            ? substr($packed, 12)
            : $packed;
    }

    /**
     * Remove the front-controller directory from the path for sub-folder
     * installs. Only strips on a path-segment boundary: with SCRIPT_NAME
     * "/app/index.php", "/app/x" → "/x" but "/application/x" is untouched.
     *
     * PHP's built-in server (luany serve) reports a request for a path with
     * an extension, e.g. "/en/feed.json", as SCRIPT_NAME "/en/feed.json":
     * that is not a front controller, so nothing is stripped.
     */
    public static function stripBasePath(string $uri, string $scriptName): string
    {
        $scriptName = str_replace('\\', '/', $scriptName);

        if (!str_ends_with(strtolower($scriptName), '.php') || $scriptName === $uri) {
            return $uri;
        }

        $scriptDir = str_replace('\\', '/', dirname($scriptName));

        if ($scriptDir === '' || $scriptDir === '/' || $scriptDir === '.') {
            return $uri;
        }

        $scriptDir = rtrim($scriptDir, '/');

        if ($uri === $scriptDir) {
            return '/';
        }

        if (str_starts_with($uri, $scriptDir . '/')) {
            return substr($uri, strlen($scriptDir));
        }

        return $uri;
    }

    public function userAgent(): string
    {
        $this->noteRead('header:user-agent');

        return $this->server['HTTP_USER_AGENT'] ?? '';
    }

    public function url(): string
    {
        $scheme = $this->isSecure() ? 'https' : 'http';
        $host   = $this->server['HTTP_HOST'] ?? 'localhost';
        return $scheme . '://' . $host . $this->uri;
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /** @return array<string, string> */
    private static function parseHeaders(): array
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace('_', '-', substr($key, 5));
                $name = ucwords(strtolower($name), '-');
                $headers[$name] = $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $name = str_replace('_', '-', $key);
                $name = ucwords(strtolower($name), '-');
                $headers[$name] = $value;
            }
        }
        return $headers;
    }

    private function normalizeHeaderName(string $name): string
    {
        return strtolower(str_replace(['_', ' '], '-', $name));
    }
}