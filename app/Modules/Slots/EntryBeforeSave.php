<?php

namespace App\Modules\Slots;

/**
 * The payload of a save of an entry, before anything is written. A module that guards a field, such as the code of a page,
 * changes the values here whatever way the save came, which means the entry form, a restored version, the API and an import.
 * The module decides for itself whether the person who saves may write what is there.
 */
final class EntryBeforeSave
{
    /**
     * @var array<string, mixed>
     */
    private array $changes = [];

    /**
     * @param array<string, mixed> $fields The values that will be saved, by field id.
     */
    public function __construct(public readonly int $modelId, private readonly array $fields)
    {
    }

    /**
     * The value that will be saved for a field, or null when there is none.
     */
    public function get(string $id): mixed
    {
        return array_key_exists($id, $this->changes) ? $this->changes[$id] : ($this->fields[$id] ?? null);
    }

    /**
     * Change the value of a field. A field the save does not carry is left out and stays out.
     */
    public function set(string $id, mixed $value): void
    {
        if (array_key_exists($id, $this->fields)) {
            $this->changes[$id] = $value;
        }
    }

    /**
     * @return array<string, mixed> The fields that a module changed, by id, with their new values.
     */
    public function changes(): array
    {
        return array_filter($this->changes, fn (mixed $value, string $id): bool => $value !== $this->fields[$id], ARRAY_FILTER_USE_BOTH);
    }
}
