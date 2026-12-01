<?php

namespace App\Data;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use InvalidArgumentException;

/**
 * The delivery keys of the content API. A key is shown once, when it is made, and only its SHA-256 hash is kept.
 *
 * A key reads `hk_` and 48 lowercase hexadecimal characters, and travels as `Authorization: Bearer hk_...`.
 */
class ApiKeys
{
    public const PREFIX = 'hk_';

    public const SCOPES = ['content.read', 'content.preview'];

    /**
     * How many seconds a `last_used_at` stays as it is, so a busy key does not write a row on every request.
     */
    private const TOUCH_SECONDS = 60;

    public function __construct(private ?BaseConnection $db = null)
    {
    }

    /**
     * The key in an `Authorization` header value, or null when the value is not a delivery key.
     */
    public static function fromHeader(string $header): ?string
    {
        return preg_match('/^Bearer\s+(hk_[a-f0-9]{48})$/', trim($header), $match) === 1 ? $match[1] : null;
    }

    /**
     * Whether a header value looks like it carries a delivery key, even a malformed one, so a mistyped key is answered as a
     * key and not tried as an access token.
     */
    public static function claimsKey(string $header): bool
    {
        return preg_match('/^Bearer\s+hk_/i', trim($header)) === 1;
    }

    public static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    /**
     * The scopes that go on a key. A key that may preview may read too.
     *
     * @param list<string> $asked
     *
     * @return list<string>
     */
    public static function scopes(array $asked): array
    {
        $scopes = array_values(array_intersect(self::SCOPES, $asked));
        if (in_array('content.preview', $scopes, true) && ! in_array('content.read', $scopes, true)) {
            array_unshift($scopes, 'content.read');
        }

        return $scopes;
    }

    /**
     * Make a key and return it with its id. The key is in the result once and is not kept.
     *
     * @param list<int>|null $modelIds The models it may read, or null for every model.
     * @param list<string>   $scopes
     * @param string|null    $expiresAt A date and time in the future, or null for a key that does not expire.
     *
     * @return array{id: int, key: string, prefix: string}
     */
    public function create(string $name, ?array $modelIds, array $scopes, ?string $expiresAt, ?int $creatorId): array
    {
        $name   = trim($name);
        $scopes = self::scopes($scopes);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('A key needs a name of up to 100 characters.');
        }
        if ($scopes === []) {
            throw new InvalidArgumentException('A key needs at least one scope.');
        }
        if ($modelIds !== null) {
            $modelIds = array_values(array_unique(array_map('intval', $modelIds)));
            sort($modelIds);
        }

        $key = self::PREFIX . bin2hex(random_bytes(24));
        $now = Time::now()->format('Y-m-d H:i:s');

        $this->db()->table('hyper_api_keys')->insert([
            'name'       => $name,
            'key_hash'   => self::hash($key),
            'prefix'     => substr($key, 0, 11),
            'model_ids'  => $modelIds === null ? null : json_encode($modelIds),
            'scopes'     => json_encode($scopes),
            'expires_at' => $expiresAt,
            'creator_id' => $creatorId,
            'created_at' => $now,
        ]);

        return ['id' => (int) $this->db()->insertID(), 'key' => $key, 'prefix' => substr($key, 0, 11)];
    }

    /**
     * The row of a key, whatever its state, or null when no key has this hash.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $key): ?array
    {
        return $this->db()->table('hyper_api_keys')->where('key_hash', self::hash($key))->get()->getRowArray();
    }

    /**
     * Whether a row can be used now, or why not.
     *
     * @param array<string, mixed> $row
     *
     * @return 'ok'|'revoked'|'expired'
     */
    public static function state(array $row, ?Time $now = null): string
    {
        if (! empty($row['revoked_at'])) {
            return 'revoked';
        }

        $expires = $row['expires_at'] ?? null;
        if ($expires !== null && $expires !== '' && ! ($now ?? Time::now())->isBefore(Time::parse((string) $expires))) {
            return 'expired';
        }

        return 'ok';
    }

    /**
     * Note that a key was used. A key used within the last minute is left as it is.
     */
    public function touch(int $id): void
    {
        $now = Time::now();
        $this->db()->query(
            'UPDATE ' . $this->db()->prefixTable('hyper_api_keys') . ' SET last_used_at = ? WHERE id = ? AND (last_used_at IS NULL OR last_used_at < ?)',
            [$now->format('Y-m-d H:i:s'), $id, $now->subSeconds(self::TOUCH_SECONDS)->format('Y-m-d H:i:s')]
        );
    }

    /**
     * Every key, newest first. The hash is not part of the rows.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->db()->table('hyper_api_keys')
            ->select('id, name, prefix, model_ids, scopes, expires_at, last_used_at, revoked_at, creator_id, created_at')
            ->orderBy('id', 'DESC')
            ->get()->getResultArray();
    }

    /**
     * Revoke a key for good. A revoked key stays in the list, so what used it can be traced.
     *
     * @return bool Whether a key was revoked now, which is false for one that does not exist or was revoked before.
     */
    public function revoke(int $id): bool
    {
        $this->db()->table('hyper_api_keys')->where('id', $id)->where('revoked_at', null)->update(['revoked_at' => Time::now()->format('Y-m-d H:i:s')]);

        return $this->db()->affectedRows() > 0;
    }

    /**
     * The caller a key row stands for.
     *
     * @param array<string, mixed> $row
     * @param list<int>            $allModelIds
     */
    public static function caller(array $row, array $allModelIds): KeyCaller
    {
        $models = $row['model_ids'] === null || $row['model_ids'] === '' ? null : json_decode((string) $row['model_ids'], true);
        $scopes = json_decode((string) $row['scopes'], true);

        return new KeyCaller(
            is_array($models) ? array_values(array_map('intval', $models)) : null,
            is_array($scopes) ? array_values(array_map('strval', $scopes)) : [],
            $allModelIds,
        );
    }

    private function db(): BaseConnection
    {
        return $this->db ??= db_connect();
    }
}
