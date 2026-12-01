<?php

namespace App\Data;

/**
 * Whoever calls the content API, a signed-in person or a delivery key. The API asks this instead of asking about a user,
 * since a key has no user.
 */
interface ApiCaller
{
    /**
     * Whether the caller may read the entries of this model.
     */
    public function canRead(int|string $modelId): bool;

    /**
     * The ids of the models whose entries the caller may not read, for leaving them out of a list.
     *
     * @return list<int>
     */
    public function hiddenIds(): array;

    /**
     * Whether the caller may see entries that are not published.
     */
    public function mayPreview(): bool;
}
