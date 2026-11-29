<?php

namespace App\Data;

/**
 * Thrown by a save that named the version it started from, when the entry has moved on to a newer one since. Nothing is
 * written, and the exception says which version is live and who saved it, so the person can decide what to do.
 */
class EditConflict extends \RuntimeException
{
    public function __construct(
        private readonly int $revisionId,
        private readonly ?string $editor,
        private readonly ?string $savedAt,
    ) {
        parent::__construct("The entry was saved again, and version $revisionId is the live one now.");
    }

    /**
     * The id of the version that is live now.
     */
    public function revisionId(): int
    {
        return $this->revisionId;
    }

    /**
     * The username of whoever saved that version, or null when that account is gone.
     */
    public function editor(): ?string
    {
        return $this->editor;
    }

    /**
     * When the entry was last saved.
     */
    public function savedAt(): ?string
    {
        return $this->savedAt;
    }
}
