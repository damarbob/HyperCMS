<?php

namespace App\Data\Entries;

/**
 * The status of an entry of a model that keeps drafts, `published` or `draft`.
 *
 * A filtered list is read through StarDust, which cannot join a column of HyperCMS, so the status of such an entry is also
 * written into its StarDust payload under a reserved field. That field is indexed, so a list can leave the drafts out, and
 * it is taken out again wherever a payload is read, so it never shows in a form, a version or an export. No model may
 * define a field with that id.
 */
final class EntryStatus
{
    public const FIELD = 'hyper_status';

    public const PUBLISHED = 'published';

    public const DRAFT = 'draft';

    public const ALL = [self::PUBLISHED, self::DRAFT];

    public static function isValid(mixed $status): bool
    {
        return is_string($status) && in_array($status, self::ALL, true);
    }

    /**
     * The fields with the status field taken out.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    public static function strip(array $fields): array
    {
        unset($fields[self::FIELD]);

        return $fields;
    }

    /**
     * The fields with the status written into them, for StarDust. A status already there keeps its place, so rewriting a
     * payload that holds the right one changes nothing.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    public static function with(array $fields, string $status): array
    {
        $fields[self::FIELD] = $status;

        return $fields;
    }
}
