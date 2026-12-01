<?php

namespace App\Modules\Slots;

/**
 * The payload of the fields of the entry form. A module that fills a field from its own screen, such as the HTML of a
 * page, keeps it out of the form. A save of the form leaves the value as it is.
 */
final class EntryFormFields
{
    /**
     * @var array<string, true>
     */
    private array $hidden = [];

    public function __construct(public readonly int $modelId)
    {
    }

    /**
     * Keep fields out of the form, by their ids.
     */
    public function hide(string ...$ids): void
    {
        foreach ($ids as $id) {
            $this->hidden[$id] = true;
        }
    }

    /**
     * @return array<string, true> The fields the form leaves out, by id.
     */
    public function hidden(): array
    {
        return $this->hidden;
    }
}
