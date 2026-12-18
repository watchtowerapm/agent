<?php

namespace Watchtower\Laravel\Support;

use function implode;
use function is_string;
use function preg_match;

/**
 * The trace of an incoming W3C `traceparent` header, as Watchtower stores it.
 *
 * The header only chooses which trace a request joins: never the request's own ID, and never
 * whether it is sampled (its flags are not read).
 *
 * @see https://www.w3.org/TR/trace-context/#traceparent-header
 *
 * @internal
 */
final class TraceParent
{
    /**
     * The trace-id as a UUID, or null for a header that is missing or not valid.
     */
    public static function trace(mixed $header): ?string
    {
        // Version 00 only; an all-zero trace-id or parent-id is not valid.
        if (! is_string($header) || preg_match(
            '/^00-(?!0{32})([0-9a-f]{8})([0-9a-f]{4})([0-9a-f]{4})([0-9a-f]{4})([0-9a-f]{12})-(?!0{16})[0-9a-f]{16}-[0-9a-f]{2}$/D',
            $header,
            $matches,
        ) !== 1) {
            return null;
        }

        return implode('-', [$matches[1], $matches[2], $matches[3], $matches[4], $matches[5]]);
    }
}
