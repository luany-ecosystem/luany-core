<?php

namespace Luany\Core\Routing;

/**
 * RouteIndex
 *
 * Finds the few routes that can match a URI, so the router does not test
 * every pattern on every request.
 *
 *   static:  URI without placeholders          → route positions
 *   dynamic: literal segments before the first
 *            placeholder ("/admin/posts/{id}"
 *            → "/admin/posts")                 → route positions
 *   depth:   the most segments in a dynamic key, so a URI with thousands of
 *            slashes costs no more than any other
 *
 * Positions keep registration order: the first route that matches still wins.
 * The index is plain arrays, stored in the route cache file.
 *
 * @phpstan-type Index array{static: array<string, list<int>>, dynamic: array<string, list<int>>, depth: int}
 */
final class RouteIndex
{
    /**
     * @param array<int, array<string, mixed>> $routes
     * @return Index
     */
    public static function build(array $routes): array
    {
        $index = ['static' => [], 'dynamic' => [], 'depth' => 0];

        foreach ($routes as $position => $route) {
            $uri = (string) $route['uri'];

            if (preg_match('/\{[a-zA-Z_][a-zA-Z0-9_]*\}/', $uri, $match, PREG_OFFSET_CAPTURE) !== 1) {
                $index['static'][$uri][] = $position;
                continue;
            }

            // "/posts/{id}" → "/posts"; "/post-{id}" and "/{page}" → "".
            $prefix = substr($uri, 0, (int) strrpos(substr($uri, 0, $match[0][1]), '/'));
            $index['dynamic'][$prefix][] = $position;
            $index['depth'] = max($index['depth'], substr_count($prefix, '/'));
        }

        return $index;
    }

    /**
     * Positions of the routes that can match $uri, in registration order.
     *
     * @param Index $index
     * @return list<int>
     */
    public static function candidates(array $index, string $uri): array
    {
        $found  = $index['static'][$uri] ?? [];
        $merged = $found === [] ? 0 : 1;

        // Every "/"-bounded prefix of the URI: "", "/admin", "/admin/posts"…
        for ($depth = 0, $end = 0; $depth <= $index['depth']; $depth++) {
            $positions = $index['dynamic'][substr($uri, 0, $end)] ?? null;
            if ($positions !== null) {
                $found = $found === [] ? $positions : [...$found, ...$positions];
                $merged++;
            }

            $next = strpos($uri, '/', $end + 1 > strlen($uri) ? strlen($uri) : $end + 1);
            if ($next === false) {
                break;
            }
            $end = $next;
        }

        if ($merged > 1) {
            sort($found);
        }

        return $found;
    }
}
