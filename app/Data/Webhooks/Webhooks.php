<?php

namespace App\Data\Webhooks;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use InvalidArgumentException;
use Throwable;

/**
 * The webhooks and the outbox of their deliveries.
 *
 * A change calls `notify()`, which writes one pending delivery for each webhook that takes the event, and `hyper:tick` sends
 * them. `notify()` never throws, since a webhook must not be the reason a save fails.
 */
class Webhooks
{
    /**
     * The most ids one delivery names. A bulk change that touches more says so with `truncated`.
     */
    public const MAX_IDS = 100;

    public function __construct(private ?BaseConnection $db = null)
    {
    }

    /**
     * Tell the webhooks that take this event, or nobody when there are none. A failure is logged and goes no further.
     *
     * @param array<string, mixed> $payload What the delivery carries, ids only.
     * @param BaseConnection|null  $db      The database of the change, or the default one.
     */
    public static function notify(string $event, array $payload, ?BaseConnection $db = null): void
    {
        try {
            (new self($db))->record($event, $payload);
        } catch (Throwable $e) {
            log_message('warning', 'The webhooks of {event} could not be recorded. {error}', ['event' => $event, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The payload of a change to entries of one model.
     *
     * @param list<int|string> $entryIds
     *
     * @return array<string, mixed>
     */
    public static function entries(int $modelId, array $entryIds, ?BaseConnection $db = null): array
    {
        $ids  = array_values(array_unique(array_map('intval', $entryIds)));
        $data = ['model' => self::model($modelId, $db)];

        if (count($ids) === 1) {
            return $data + ['entry' => ['id' => $ids[0]]];
        }

        return $data + ['entries' => array_map(static fn (int $id): array => ['id' => $id], array_slice($ids, 0, self::MAX_IDS)), 'truncated' => count($ids) > self::MAX_IDS];
    }

    /**
     * A model as a webhook names it, by id and handle.
     *
     * @return array{id: int, handle: string|null}
     */
    public static function model(int $modelId, ?BaseConnection $db = null): array
    {
        try {
            $row = ($db ?? db_connect())->table('hyper_models')->select('handle')->where('id', $modelId)->get()->getRow();
        } catch (Throwable) {
            $row = null;
        }

        return ['id' => $modelId, 'handle' => $row !== null && $row->handle !== null && $row->handle !== '' ? (string) $row->handle : null];
    }

    /**
     * Make a webhook. The secret is in the result once and is not shown again, though the webhook keeps it to sign with.
     *
     * @param list<string>|null $events The events it takes, or null for every event.
     *
     * @return array{id: int, secret: string}
     *
     * @throws InvalidArgumentException With a message for the person who made it.
     */
    public function create(string $name, string $url, ?array $events, ?int $creatorId): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException(lang('Webhooks.nameInvalid'));
        }
        if ($events !== null) {
            $events = array_values(array_unique(array_filter($events, [Events::class, 'isValid'])));
            if ($events === []) {
                throw new InvalidArgumentException(lang('Webhooks.eventsRequired'));
            }
        }
        Target::check($url, self::allowPrivate());

        $secret = 'whsec_' . bin2hex(random_bytes(24));
        $this->db()->table('hyper_webhooks')->insert([
            'name'       => $name,
            'url'        => trim($url),
            'secret'     => $secret,
            'events'     => $events === null ? null : json_encode($events),
            'active'     => 1,
            'creator_id' => $creatorId,
            'created_at' => $this->now(),
        ]);

        return ['id' => (int) $this->db()->insertID(), 'secret' => $secret];
    }

    /**
     * Every webhook, newest first, without its secret.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->db()->table('hyper_webhooks')->select('id, name, url, events, active, creator_id, created_at')->orderBy('id', 'DESC')->get()->getResultArray();
    }

    /**
     * One webhook with its secret, for signing.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db()->table('hyper_webhooks')->where('id', $id)->get()->getRowArray();
    }

    public function setActive(int $id, bool $active): bool
    {
        $this->db()->table('hyper_webhooks')->where('id', $id)->update(['active' => $active ? 1 : 0]);

        return $this->db()->affectedRows() > 0;
    }

    /**
     * Delete a webhook and what is waiting for it.
     */
    public function delete(int $id): bool
    {
        $this->db()->table('hyper_webhook_deliveries')->where('webhook_id', $id)->delete();
        $this->db()->table('hyper_webhooks')->where('id', $id)->delete();

        return $this->db()->affectedRows() > 0;
    }

    /**
     * Write one pending delivery for each active webhook that takes the event, or for one webhook only.
     *
     * @param array<string, mixed> $payload
     *
     * @return list<int> The ids of the deliveries.
     */
    public function record(string $event, array $payload, ?int $onlyWebhook = null): array
    {
        $builder = $this->db()->table('hyper_webhooks')->select('id, events')->where('active', 1);
        if ($onlyWebhook !== null) {
            $builder->where('id', $onlyWebhook);
        }

        $now = $this->now();
        $ids = [];
        foreach ($builder->get()->getResultArray() as $webhook) {
            if ($onlyWebhook === null && ! self::takes($webhook['events'], $event)) {
                continue;
            }

            $this->db()->table('hyper_webhook_deliveries')->insert([
                'webhook_id'      => (int) $webhook['id'],
                'event'           => $event,
                'payload'         => (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status'          => 'pending',
                'attempts'        => 0,
                'next_attempt_at' => $now,
                'created_at'      => $now,
            ]);
            $ids[] = (int) $this->db()->insertID();
        }

        return $ids;
    }

    /**
     * Whether a webhook with this list of events takes the event. No list means every event.
     */
    public static function takes(?string $events, string $event): bool
    {
        if ($events === null || $events === '') {
            return true;
        }

        $list = json_decode($events, true);

        return is_array($list) && in_array($event, $list, true);
    }

    /**
     * The newest deliveries with the name of their webhook.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 50, ?int $webhookId = null): array
    {
        $builder = $this->db()->table('hyper_webhook_deliveries d')
            ->select('d.id, d.webhook_id, w.name AS webhook, d.event, d.status, d.attempts, d.next_attempt_at, d.response_status, d.error, d.created_at, d.delivered_at')
            ->join('hyper_webhooks w', 'w.id = d.webhook_id', 'left')
            ->orderBy('d.id', 'DESC')
            ->limit(max(1, min(200, $limit)));
        if ($webhookId !== null) {
            $builder->where('d.webhook_id', $webhookId);
        }

        return $builder->get()->getResultArray();
    }

    /**
     * Delete the deliveries that are finished and older than a number of days.
     */
    public function prune(int $days = 30): int
    {
        $before = Time::now()->subDays($days)->format('Y-m-d H:i:s');
        $this->db()->table('hyper_webhook_deliveries')->where('status !=', 'pending')->where('created_at <', $before)->delete();

        return $this->db()->affectedRows();
    }

    /**
     * Whether an address on a private network may be a target, which the site says in the setting `Webhooks.allowPrivate`.
     */
    public static function allowPrivate(): bool
    {
        try {
            helper('setting');

            return (bool) setting('Webhooks.allowPrivate');
        } catch (Throwable) {
            return false;
        }
    }

    private function now(): string
    {
        return Time::now()->format('Y-m-d H:i:s');
    }

    private function db(): BaseConnection
    {
        return $this->db ??= db_connect();
    }
}
