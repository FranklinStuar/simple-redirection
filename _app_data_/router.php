<?php
declare(strict_types=1);

/**
 * Find the first matching rule for the given request path.
 *
 * @param  string  $path   Decoded request path, e.g. "/old-page"
 * @param  array[] $rules  Array of rule arrays (each with "from" and "to" keys)
 * @return array|null      The matched rule, or null if none match
 */
function router_find_rule(string $path, array $rules): ?array
{
    // Normalize: remove trailing slash unless it is the root
    $normalized = rtrim($path, '/') ?: '/';

    foreach ($rules as $rule) {
        $sources = (array) ($rule['from'] ?? []);
        foreach ($sources as $from) {
            if ((rtrim($from, '/') ?: '/') === $normalized) {
                return $rule;
            }
        }
    }

    return null;
}

/**
 * Build the final redirect URL, optionally forwarding the original query string.
 *
 * @param  string $to          Destination URL
 * @param  bool   $passParams  Whether to append the original query string
 * @param  string $queryString Raw query string from the original request (without "?")
 * @return string              Final URL to redirect to
 */
function router_build_url(string $to, bool $passParams, string $queryString): string
{
    if (!$passParams || $queryString === '') {
        return $to;
    }

    $separator = str_contains($to, '?') ? '&' : '?';

    return $to . $separator . $queryString;
}

/**
 * Extract the decoded request path from the current HTTP request.
 * Strips the query string, returns "/" for empty paths.
 *
 * @return string
 */
function router_get_path(): string
{
    $uri  = $_SERVER['REQUEST_URI'] ?? '/';
    $path = parse_url($uri, PHP_URL_PATH) ?: '/';

    return rawurldecode($path);
}
