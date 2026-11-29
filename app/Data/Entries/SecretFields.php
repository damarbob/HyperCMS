<?php

namespace App\Data\Entries;

use CodeIgniter\Database\BaseConnection;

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
     * The ids of the fields that were a password field in any saved version of these models, by model id. A field removed
     * from a model stays registered, so the values old entries hold for it survive, and they are still passwords.
     *
     * @param list<int> $modelIds
     *
     * @return array<int, list<string>>
     */
    public static function pastIds(array $modelIds, ?BaseConnection $db = null): array
    {
        if ($modelIds === []) {
            return [];
        }

        $found = [];
        $rows  = ($db ?? db_connect())->table('hyper_model_revisions')->select('model_id, fields')->whereIn('model_id', $modelIds)->like('fields', 'password')->get()->getResultArray();

        foreach ($rows as $row) {
            foreach (self::ids($row['fields']) as $id) {
                $found[(int) $row['model_id']][$id] = $id;
            }
        }

        return array_map('array_values', $found);
    }

    /**
     * Entry rows without their secret values. Each row names its own definition in `model_fields` and holds its values as
     * JSON text in `fields`. A secret field is one the definition holds now or held in an earlier saved version. The
     * `default` of a secret field is taken out of `model_fields` too. A row of a model with no secret field is returned as it is.
     *
     * @param list<array<string, mixed>>                          $rows
     * @param (callable(list<int>): array<int, list<string>>)|null $past Finds the earlier secret fields of models. It reads the saved versions when left out.
     *
     * @return list<array<string, mixed>>
     */
    public static function remove(array $rows, ?callable $past = null): array
    {
        $models = [];
        foreach ($rows as $row) {
            if (isset($row['model_id'])) {
                $models[(int) $row['model_id']] = (int) $row['model_id'];
            }
        }
        $earlier = ($past ?? self::pastIds(...))(array_values($models));
        $known   = [];

        foreach ($rows as $index => $row) {
            $definition = (string) ($row['model_fields'] ?? '');
            $current    = $known[$definition] ??= self::ids($definition);
            $secret     = array_values(array_unique([...$current, ...($earlier[(int) ($row['model_id'] ?? 0)] ?? [])]));
            if ($secret !== [] && isset($row['fields'])) {
                $rows[$index]['fields'] = self::strip((string) $row['fields'], $secret);
            }
            if ($current !== [] && isset($row['model_fields'])) {
                $rows[$index]['model_fields'] = self::withoutDefaults($definition);
            }
        }

        return $rows;
    }

    /**
     * A model definition without the `default` of its secret fields, since a default is a value too. The text is returned
     * as it was when no secret field has one.
     */
    private static function withoutDefaults(string $definition): string
    {
        $fields  = json_decode($definition);
        $changed = false;

        foreach (is_array($fields) ? $fields : [] as $field) {
            if (is_object($field) && ($field->type ?? null) === 'text' && ($field->format ?? null) === 'password' && property_exists($field, 'default')) {
                unset($field->default);
                $changed = true;
            }
        }

        return $changed ? (string) json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) : $definition;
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
