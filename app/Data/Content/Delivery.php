<?php

namespace App\Data\Content;

/**
 * The ETag of a content answer and the check of `If-None-Match`, which let a site that asked before get a 304 and keep its copy.
 *
 * The tag is made of what the answer depends on and never of the answer itself, so a request that matches costs no read.
 */
final class Delivery
{
    /**
     * @param array<string, mixed> $parts What the answer depends on, such as the path, the query, who asked and the write versions.
     */
    public static function etag(array $parts): string
    {
        return '"' . substr(hash('sha256', (string) json_encode(self::sorted($parts))), 0, 32) . '"';
    }

    /**
     * Whether an `If-None-Match` header names this tag. It may list several, carry the weak mark `W/` in front of a tag, or be `*`.
     */
    public static function matches(string $header, string $etag): bool
    {
        $header = trim($header);
        if ($header === '') {
            return false;
        }
        if ($header === '*') {
            return true;
        }

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }
            if ($candidate === $etag) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sort the keys all the way down, so two queries that differ only in the order of their parameters share a tag.
     */
    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::sorted(...), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
