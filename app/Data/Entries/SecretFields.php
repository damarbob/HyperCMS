<?php

namespace App\Data\Entries;

/**
 * The fields whose values are kept from exports and from the API, which are the text fields of the password format.
 *
 * Their values are stored as written, so everything that hands entries to someone else has to leave them out.
 */
final class SecretFields
{
    /**
     * Whether the values of a field of this definition are secret.
     *
     * @param array<mixed> $field
     */
    public static function is(array $field): bool
    {
        return ($field['type'] ?? null) === 'text' && ($field['format'] ?? null) === 'password';
    }
}
