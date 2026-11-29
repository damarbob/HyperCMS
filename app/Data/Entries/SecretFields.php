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

    /**
     * The ids of the secret fields of a model definition.
     *
     * @return list<string>
     */
    public static function ids(?string $definition): array
    {
        $fields = json_decode((string) $definition, true);
        $ids    = [];

        foreach (is_array($fields) ? $fields : [] as $field) {
            if (is_array($field) && self::is($field) && is_string($field['id'] ?? null)) {
                $ids[] = $field['id'];
            }
        }

        return $ids;
    }

    /**
     * Entry rows without their secret values. Each row names its own definition in `model_fields` and holds its values as
     * JSON text in `fields`. A row of a model with no secret field is returned as it is.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    public static function remove(array $rows): array
    {
        $known = [];

        foreach ($rows as $index => $row) {
            $definition = (string) ($row['model_fields'] ?? '');
            $secret     = $known[$definition] ??= self::ids($definition);
            if ($secret !== [] && isset($row['fields'])) {
                $rows[$index]['fields'] = self::strip((string) $row['fields'], $secret);
            }
        }

        return $rows;
    }

    /**
     * The values of one entry without the given fields. Text that cannot be read gives no values at all, since it cannot be
     * shown to hold none of them.
     *
     * @param list<string> $secret
     */
    private static function strip(string $text, array $secret): string
    {
        $values = json_decode($text);

        if (is_object($values)) {
            foreach ($secret as $id) {
                unset($values->{$id});
            }
        } elseif (is_array($values)) {
            // The list of {id, value} of an earlier version.
            $values = array_values(array_filter($values, static fn ($item): bool => ! is_object($item) || ! in_array($item->id ?? null, $secret, true)));
        } else {
            return '{}';
        }

        return (string) json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
