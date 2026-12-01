<?php

namespace App\Data\Webhooks;

/**
 * The events a webhook can take. Each says that something changed and names it by id, and none carries content.
 */
final class Events
{
    public const ENTRY_CREATED     = 'entry.created';
    public const ENTRY_UPDATED     = 'entry.updated';
    public const ENTRY_TRASHED     = 'entry.trashed';
    public const ENTRY_RESTORED    = 'entry.restored';
    public const ENTRY_PURGED      = 'entry.purged';
    public const ENTRY_PUBLISHED   = 'entry.published';
    public const ENTRY_UNPUBLISHED = 'entry.unpublished';
    public const TRASH_EMPTIED     = 'trash.emptied';
    public const SCHEMA_CHANGED    = 'schema.changed';

    /**
     * Sent to one webhook when a person presses the test button. A webhook cannot subscribe to it.
     */
    public const PING = 'webhook.ping';

    public const ALL = [
        self::ENTRY_CREATED,
        self::ENTRY_UPDATED,
        self::ENTRY_TRASHED,
        self::ENTRY_RESTORED,
        self::ENTRY_PURGED,
        self::ENTRY_PUBLISHED,
        self::ENTRY_UNPUBLISHED,
        self::TRASH_EMPTIED,
        self::SCHEMA_CHANGED,
    ];

    public static function isValid(mixed $event): bool
    {
        return is_string($event) && in_array($event, self::ALL, true);
    }
}
