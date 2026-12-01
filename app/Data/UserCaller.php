<?php

namespace App\Data;

use CodeIgniter\Shield\Entities\User;

/**
 * A signed-in person calling the API. What they may read follows their roles, and a person who may read a model may
 * also see its entries that are not published.
 */
final class UserCaller implements ApiCaller
{
    public function __construct(private readonly User $user, private readonly ModelAccess $access)
    {
    }

    public function canRead(int|string $modelId): bool
    {
        return $this->access->canRead($this->user, $modelId);
    }

    public function hiddenIds(): array
    {
        return $this->access->hiddenIds($this->user);
    }

    public function mayPreview(): bool
    {
        return true;
    }
}
