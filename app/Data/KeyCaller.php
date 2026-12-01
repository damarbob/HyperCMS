<?php

namespace App\Data;

/**
 * A delivery key calling the API. It reads the models it lists and nothing else, and sees unpublished entries only with
 * the `content.preview` scope.
 */
final class KeyCaller implements ApiCaller
{
    /**
     * @param list<int>|null $modelIds The models the key lists, or null for every model.
     * @param list<string>   $scopes   `content.read` and `content.preview`.
     * @param list<int>      $allIds   The ids of every model, which the hidden ones are worked out from.
     */
    public function __construct(
        private readonly ?array $modelIds,
        private readonly array $scopes,
        private readonly array $allIds,
    ) {
    }

    public function canRead(int|string $modelId): bool
    {
        if (! in_array('content.read', $this->scopes, true) && ! in_array('content.preview', $this->scopes, true)) {
            return false;
        }

        return $this->modelIds === null || in_array((int) $modelId, $this->modelIds, true);
    }

    public function hiddenIds(): array
    {
        return array_values(array_filter($this->allIds, fn (int $id): bool => ! $this->canRead($id)));
    }

    public function mayPreview(): bool
    {
        return in_array('content.preview', $this->scopes, true);
    }
}
