<?php

namespace PagingSystem\Libraries;

use PagingSystem\Config\PagingSystem as PagingConfig;

/**
 * The address of a page as a new page may take it: lower case words joined by hyphens or underscores, in one or more
 * parts with a slash between them, and not an address that belongs to the application.
 */
final class PageAddress
{
    public const LIMIT = 150;

    private const SHAPE = '#^[a-z0-9]+(?:[-_][a-z0-9]+)*(?:/[a-z0-9]+(?:[-_][a-z0-9]+)*)*$#D';

    /**
     * What a person typed, in the shape it is stored in. Spaces and slashes around it are dropped, and capitals made small.
     */
    public static function clean(string $typed): string
    {
        return strtolower(trim($typed, " \t\n\r\0\x0B/"));
    }

    /**
     * The address that a title makes, which may be empty.
     */
    public static function fromTitle(string $title): string
    {
        helper(['url', 'text']);
        $slug = url_title(convert_accented_characters(trim($title)), '-', true);

        // `url_title()` keeps letters of other scripts, which an address of this shape does not take.
        $slug = trim((string) preg_replace('/[^a-z0-9_-]+|[-_]{2,}/', '-', $slug), '-_');

        return rtrim(substr($slug, 0, self::LIMIT), '-_');
    }

    /**
     * What is wrong with a cleaned address, as the key of a message in the language file of the module, or null.
     */
    public static function problem(string $address): ?string
    {
        if ($address === '') {
            return 'addressEmpty';
        }
        if (strlen($address) > self::LIMIT || preg_match(self::SHAPE, $address) !== 1) {
            return 'addressBad';
        }

        return in_array(explode('/', $address)[0], config(PagingConfig::class)->excludedPrefixes, true) ? 'addressReserved' : null;
    }
}
