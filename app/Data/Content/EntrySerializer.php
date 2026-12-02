<?php

namespace App\Data\Content;

use App\Data\Entries\SecretFields;
use App\Fields\AbstractField;
use Closure;

/**
 * Turns entry rows into what the content API hands out. A row holds its values as JSON text and its model's definition,
 * and the API wants the values as typed fields: files as objects with an address, relations as ids, dates in ISO 8601.
 *
 * Only the fields the definition has now are given, so a field that was removed from a model never leaks through the
 * values old entries still hold. The values of a password field are never given, and the field is left out altogether.
 */
final class EntrySerializer
{
    /**
     * The most entries one request fills in for a relation, so a field pointing at a large model cannot turn one request
     * into a walk of it. The ids past the cap stay as `{id}`.
     */
    public const MAX_POPULATED = 100;

    /**
     * @param Closure(list<int>): array<int, array<string, mixed>> $files    The library files by id, as `Files::findMany` answers.
     * @param Closure(list<int>): list<array<string, mixed>>        $entries  The entry rows with these ids that the caller may read.
     * @param array<int, array<string, mixed>>                      $models   Every model by id, with its `handle` and `slug_field`.
     * @param (Closure(list<int>): array<int, list<string>>)|null   $pastSecrets Finds the earlier password fields of models, as `SecretFields::remove` takes it.
     * @param (Closure(int): list<string>)|null                     $private     The ids of the fields of a model that are never given, such as data only a module's editor reads.
     */
    public function __construct(
        private readonly Closure $files,
        private readonly Closure $entries,
        private readonly array $models,
        private readonly ?Closure $pastSecrets = null,
        private readonly ?Closure $private = null,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $rows     Entry rows with their `fields` and `model_fields` as JSON text.
     * @param list<string>|null          $only     The field ids to give, or null for every field.
     * @param list<string>               $populate The relation field ids to fill in with the entry they point at, or `*` for every one.
     *
     * @return list<array<string, mixed>>
     */
    public function serialize(array $rows, ?array $only = null, array $populate = []): array
    {
        $prepared = $this->prepare($rows);
        $filled   = $this->fill($prepared, $populate);

        // The files of the fields that are given, and of every field of an entry filled in, in one lookup.
        $fileIds = [];
        foreach (['main' => $prepared, 'filled' => array_values($filled)] as $which => $entries) {
            foreach ($entries as $entry) {
                foreach ($entry['definition'] as $field) {
                    if (($field['type'] ?? null) === 'file' && ($which === 'filled' || $only === null || in_array($field['id'], $only, true))) {
                        array_push($fileIds, ...$this->ids($entry['values'][$field['id']] ?? null));
                    }
                }
            }
        }
        $files = $fileIds === [] ? [] : ($this->files)(array_values(array_unique($fileIds)));

        return array_map(fn (array $entry): array => $this->entry($entry, $only, $populate, $filled, $files), $prepared);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array{row: array<string, mixed>, definition: list<array<string, mixed>>, values: array<string, mixed>}>
     */
    private function prepare(array $rows): array
    {
        $prepared = [];
        foreach (SecretFields::remove($rows, $this->pastSecrets) as $row) {
            $definition = json_decode((string) ($row['model_fields'] ?? ''), true);
            $values     = json_decode((string) ($row['fields'] ?? ''), true);

            $prepared[] = [
                'row'        => $row,
                'definition' => array_values(array_filter(is_array($definition) ? $definition : [], static fn ($field): bool => is_array($field) && is_string($field['id'] ?? null))),
                'values'     => is_array($values) && ! array_is_list($values) ? $values : [],
            ];
        }

        return $prepared;
    }

    /**
     * The entries that the relations to fill in point at, by id.
     *
     * @param list<array{row: array<string, mixed>, definition: list<array<string, mixed>>, values: array<string, mixed>}> $prepared
     * @param list<string>                                                                                           $populate
     *
     * @return array<int, array{row: array<string, mixed>, definition: list<array<string, mixed>>, values: array<string, mixed>}>
     */
    private function fill(array $prepared, array $populate): array
    {
        if ($populate === []) {
            return [];
        }

        $ids = [];
        foreach ($prepared as $entry) {
            foreach ($entry['definition'] as $field) {
                if (($field['type'] ?? null) === 'relation' && $this->wanted($field['id'], $populate)) {
                    array_push($ids, ...$this->ids($entry['values'][$field['id']] ?? null));
                }
            }
        }

        $ids = array_slice(array_values(array_unique($ids)), 0, self::MAX_POPULATED);
        if ($ids === []) {
            return [];
        }

        $found = [];
        foreach ($this->prepare(($this->entries)($ids)) as $entry) {
            $found[(int) $entry['row']['id']] = $entry;
        }

        return $found;
    }

    /**
     * @param array{row: array<string, mixed>, definition: list<array<string, mixed>>, values: array<string, mixed>}                       $entry
     * @param list<string>|null                                                                                                           $only
     * @param list<string>                                                                                                                $populate
     * @param array<int, array{row: array<string, mixed>, definition: list<array<string, mixed>>, values: array<string, mixed>}>          $filled
     * @param array<int, array<string, mixed>>                                                                                            $files
     *
     * @return array<string, mixed>
     */
    private function entry(array $entry, ?array $only, array $populate, array $filled, array $files): array
    {
        $row     = $entry['row'];
        $model   = $this->models[(int) ($row['model_id'] ?? 0)] ?? [];
        $fields  = [];
        $slugged = (string) ($model['slug_field'] ?? '');
        $private = $this->private === null ? [] : ($this->private)((int) ($row['model_id'] ?? 0));

        foreach ($entry['definition'] as $field) {
            $id = $field['id'];
            if (($only !== null && ! in_array($id, $only, true)) || self::secret($field) || in_array($id, $private, true)) {
                continue;
            }
            $fields[$id] = $this->value($field, $entry['values'][$id] ?? null, $this->wanted($id, $populate), $filled, $files);
        }

        $out = [
            'id'         => (int) $row['id'],
            'model'      => (string) (($model['handle'] ?? '') !== '' ? $model['handle'] : ($row['model_id'] ?? '')),
            'created_at' => self::iso($row['created_at'] ?? null),
            'updated_at' => self::iso($row['date_modified'] ?? null),
        ];
        if ($slugged !== '') {
            $slug        = $entry['values'][$slugged] ?? null;
            $out['slug'] = is_string($slug) && $slug !== '' ? $slug : null;
        }
        $out['fields'] = (object) $fields;

        return $out;
    }

    /**
     * @param array<string, mixed>                                                                                               $field
     * @param array<int, array{row: array<string, mixed>, definition: list<array<string, mixed>>, values: array<string, mixed>}> $filled
     * @param array<int, array<string, mixed>>                                                                                   $files
     */
    private function value(array $field, mixed $value, bool $populate, array $filled, array $files): mixed
    {
        $many = AbstractField::flag($field['multiple'] ?? false);

        switch ($field['type'] ?? null) {
            case 'file':
                $objects = [];
                foreach ($this->ids($value) as $id) {
                    if (isset($files[$id])) {
                        $objects[] = self::file($files[$id]);
                    }
                }

                return $many ? $objects : ($objects[0] ?? null);

            case 'relation':
                $objects = array_map(fn (int $id): array => $populate && isset($filled[$id]) ? $this->nested($filled[$id], $files) : ['id' => $id], $this->ids($value));

                return $many ? $objects : ($objects[0] ?? null);

            case 'datetime':
                return self::iso($value);

            default:
                return $value;
        }
    }

    /**
     * An entry filled in for a relation. Its own relations stay as ids, so a request never walks further than one level.
     *
     * @param array{row: array<string, mixed>, definition: list<array<string, mixed>>, values: array<string, mixed>} $entry
     * @param array<int, array<string, mixed>>                                                                      $files
     *
     * @return array<string, mixed>
     */
    private function nested(array $entry, array $files): array
    {
        return $this->entry($entry, null, [], [], $files);
    }

    /**
     * @param array<string, mixed> $file A row of the media library.
     *
     * @return array{id: int, url: string, name: string, mime: string, alt: string}
     */
    private static function file(array $file): array
    {
        return [
            'id'   => (int) $file['id'],
            'url'  => \App\Data\Files::url($file),
            'name' => (string) $file['name'],
            'mime' => (string) ($file['mime'] ?? ''),
            'alt'  => (string) ($file['alt'] ?? ''),
        ];
    }

    /**
     * A date and time in ISO 8601 and UTC, or null when the value is not one. The tables keep dates in UTC without an
     * offset, as `2026-01-05 09:30:00`.
     */
    public static function iso(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(\.\d{1,6})?)?$/', trim($value), $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return sprintf('%s-%s-%sT%s:%s:%s%sZ', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6] ?? '00', $m[7] ?? '');
    }

    /**
     * @param array<string, mixed> $field
     */
    private static function secret(array $field): bool
    {
        return SecretFields::is($field);
    }

    /**
     * @param list<string> $populate
     */
    private function wanted(string $fieldId, array $populate): bool
    {
        return in_array('*', $populate, true) || in_array($fieldId, $populate, true);
    }

    /**
     * The positive whole numbers in a stored value, which is one id or a list of them.
     *
     * @return list<int>
     */
    private function ids(mixed $value): array
    {
        $found = [];
        foreach (is_array($value) ? $value : [$value] as $id) {
            if (is_int($id) && $id > 0) {
                $found[] = $id;
            }
        }

        return $found;
    }
}
