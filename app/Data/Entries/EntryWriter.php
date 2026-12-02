<?php

namespace App\Data\Entries;

use App\Data\EditConflict;
use App\Data\LookupException;
use App\Data\ModelStore;
use App\Data\NamedLock;
use App\Data\Transacts;
use App\Data\Webhooks\Events;
use App\Data\Webhooks\Webhooks;
use App\Data\WriteVersions;
use App\Libraries\Upgrade\Payload;
use App\Modules\Slots;
use App\Modules\Slots\EntryBeforeSave;
use App\Libraries\Upgrade\Preflight;
use Closure;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use StarDust\Exception\EntryNotFoundException;
use stdClass;
use Throwable;

/**
 * Every write to an entry. EntryStore hands create, update, trash, restore, emptyTrash, purge and
 * clearHistory here.
 *
 * CodeIgniter talks to MySQL through MySQLi and StarDust needs PDO, so the two cannot share a
 * transaction. Every write therefore runs in one order, which leaves a repairable state when the
 * process dies halfway:
 *
 * 1. The HyperCMS rows, in one transaction. The new payload waits in its revision row.
 * 2. StarDust.
 * 3. The HyperCMS rows again, to record the StarDust id, clear the revision's payload, and raise the
 *    write versions. The versions rise last, so a list built between the steps is never cached under
 *    the new number with the old state.
 *
 * One writer at a time touches an entry, through the MySQL named lock `hyper_entry_<id>`. A live row
 * whose `sd_entry_id` is NULL is a create or restore in progress, and `hyper:repair` finishes
 * whatever a crash left.
 */
class EntryWriter
{
    use Transacts;

    public function __construct(
        private ?BaseConnection $db = null,
        private ?EntryEngine $engine = null,
        private ?WriteVersions $versions = null,
        private ?NamedLock $locks = null,
        private ?ModelStore $models = null,
    ) {
    }

    /**
     * Create an entry and return its public id.
     *
     * @param array $data The `model_id` and the `fields` as the admin sends them, a JSON object or the older list.
     *
     * @throws InvalidArgumentException When the model id or the fields cannot be used.
     * @throws LookupException          When there is no such model.
     */
    public function create(array $data, int $userId): int
    {
        if (! isset($data['model_id']) || ! is_numeric($data['model_id'])) {
            throw new InvalidArgumentException('An entry needs a `model_id`.');
        }
        $modelId         = (int) $data['model_id'];
        [$text, $fields] = $this->screened($modelId, ...$this->payload($data['fields'] ?? null, $this->filterableKinds($modelId)));

        // The model is registered before anything is written, so a failure here leaves nothing behind.
        $model     = $this->model($modelId);
        $sdModelId = $model['sd_model_id'] !== null ? (int) $model['sd_model_id'] : $this->models()->ensureRegistered($modelId);
        $status    = $this->statusFor($model, $data['status'] ?? null, EntryStatus::PUBLISHED);
        if ($model['has_drafts']) {
            $fields = EntryStatus::with($fields, $status);
        }

        $db  = $this->db();
        $now = $this->now();

        // Step 1. The entry has no StarDust id yet, so lists skip it until step 3. The lock is taken as soon as the
        // id exists, before the commit, so `hyper:repair` cannot find the unfinished row and write it to StarDust
        // while this request still means to.
        $lockName = null;

        try {
            [$id, $revisionId] = $this->transact(function () use ($db, $modelId, $userId, $text, $now, $status, &$lockName): array {
                $db->table('hyper_entries')->insert([
                    'model_id'      => $modelId,
                    'creator_id'    => $userId,
                    'editor_id'     => $userId,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                    'payload_bytes' => strlen($text),
                    'status'        => $status,
                    'published_at'  => $status === EntryStatus::PUBLISHED ? $now : null,
                ]);
                $id = (int) $db->insertID();

                $lockName = NamedLock::forEntry($id);
                $this->locks()->acquire($lockName);

                $revisionId = $this->insertRevision($id, $text, $userId, $now);
                $db->table('hyper_entries')->where('id', $id)->update(['current_revision_id' => $revisionId]);

                return [$id, $revisionId];
            });

            // Step 2.
            $sdId = $this->engine()->write($sdModelId, $fields);

            // Step 3.
            $this->recordLive($id, $sdId, $revisionId);
            $this->versions()->bump([$modelId]);
        } finally {
            if ($lockName !== null) {
                $this->locks()->release($lockName);
            }
        }

        $this->announce(Events::ENTRY_CREATED, $modelId, [$id]);
        if ($model['has_drafts'] && $status === EntryStatus::PUBLISHED) {
            $this->announce(Events::ENTRY_PUBLISHED, $modelId, [$id]);
        }

        return $id;
    }

    /**
     * Save a new version of an entry.
     *
     * @param int|null $expectedRevision The id of the version the caller started from, to refuse a save that would replace
     *                                   a newer one. Null saves whatever the entry holds now.
     *
     * @throws InvalidArgumentException When the fields cannot be used.
     * @throws LookupException          When there is no such entry.
     * @throws EditConflict             When the live version is not the expected one.
     */
    public function update(int $id, array $data, int $userId, ?int $expectedRevision = null): void
    {
        $modelId         = (int) ($this->db()->table('hyper_entries')->select('model_id')->where('id', $id)->get()->getRow()->model_id ?? 0);
        [$text, $fields] = $this->screened($modelId, ...$this->payload($data['fields'] ?? null, $this->filterableKinds($modelId)));

        $asked = $data['status'] ?? null;
        // The status before the save and after it, for the webhooks.
        $change = [null, null];

        $this->locks()->run(NamedLock::forEntry($id), function () use ($id, $userId, $text, $fields, $expectedRevision, $asked, &$change): void {
            $entry = $this->entryRow($id);
            if ($entry === null) {
                throw new LookupException("Entry $id does not exist.");
            }
            $before = $this->statusOf($entry);

            // Checked under the lock, so no other save can slip in between this look and the write.
            if ($expectedRevision !== null && (int) $entry['current_revision_id'] !== $expectedRevision) {
                throw new EditConflict((int) $entry['current_revision_id'], $this->userName($entry['editor_id']), $entry['updated_at']);
            }

            $db  = $this->db();
            $now = $this->now();

            // A trashed entry has no live StarDust row. Its new version becomes the snapshot a restore reads.
            if ($entry['deleted_at'] !== null) {
                $this->transact(function () use ($id, $userId, $text, $now): void {
                    $this->supersede($id, $userId, $text, $now);
                });
                $this->versions()->bump([(int) $entry['model_id']]);
                $change = [$before, $before];

                return;
            }

            $current = $this->currentRevision($entry);

            // A save that names no status keeps the one the entry has.
            $status          = $this->statusFor($entry, $asked, $before);
            $entry['status'] = $status;

            // Step 1. The live payload is copied out of StarDust into the version it belongs to, unless that
            // version already holds one. That means an earlier save stopped before step 3, and the payload it
            // holds is the one that was meant to be live.
            $copy = null;
            if ($entry['sd_entry_id'] !== null && $current !== null && $current['fields'] === null) {
                $copy = $this->snapshotOf((int) $entry['sd_entry_id'], $id);
            }

            $revisionId = $this->transact(function () use ($db, $id, $userId, $text, $now, $current, $copy, $status, $before): int {
                if ($copy !== null) {
                    $db->table('hyper_entry_revisions')->where('id', (int) $current['id'])->update(['fields' => $copy]);
                }

                $revisionId = $this->supersede($id, $userId, $text, $now);
                $this->recordStatus($id, $status, $before, $now);

                return $revisionId;
            });

            // Step 2.
            $sdId = $this->push($entry, $fields);

            // Step 3.
            $this->recordLive($id, $sdId, $revisionId);
            $this->versions()->bump([(int) $entry['model_id']]);
            $change = [$before, $status];
        });

        [$before, $after] = $change;
        $this->announce(Events::ENTRY_UPDATED, $modelId, [$id]);
        if ($before !== $after) {
            $this->announce($after === EntryStatus::PUBLISHED ? Events::ENTRY_PUBLISHED : Events::ENTRY_UNPUBLISHED, $modelId, [$id]);
        }
    }

    /**
     * Move entries to the trash.
     */
    public function trash(array $ids, int $userId): void
    {
        $this->eachAndAnnounce(Events::ENTRY_TRASHED, $this->ids($ids), fn (int $id): ?int => $this->trashOne($id, $userId));
    }

    /**
     * Bring entries back from the trash.
     *
     * An entry whose model is trashed or gone stays in the trash, because it would come back with no model to show it under.
     */
    public function restore(array $ids): void
    {
        $this->eachAndAnnounce(Events::ENTRY_RESTORED, $this->ids($ids), fn (int $id): ?int => $this->restoreOne($id, true));
    }

    /**
     * Delete the trashed entries for good, and their saved versions.
     *
     * @param int|null $modelId Delete the trash of this model only. Null empties the trash of every model.
     */
    public function emptyTrash(?int $modelId = null): void
    {
        $this->deleteTrashed(Events::TRASH_EMPTIED, $modelId === null ? '' : ' AND model_id = ?', $modelId === null ? [] : [$modelId]);
    }

    /**
     * Delete these entries for good, and their saved versions. An id of an entry that is not in the trash is left alone.
     */
    public function purge(array $ids): void
    {
        foreach (array_chunk($this->ids($ids), 500) as $chunk) {
            // `ids()` has made every one of these a whole number.
            $this->deleteTrashed(Events::ENTRY_PURGED, ' AND id IN (' . implode(',', $chunk) . ')', []);
        }
    }

    /**
     * Delete the trashed entries that also meet a condition, a batch at a time.
     *
     * StarDust 0.3 has no hard delete, so the rows it holds for them stay soft-deleted and nothing points at them.
     *
     * @param string    $event     What the webhooks are told, once for each model that lost entries in a batch of ids.
     * @param string    $condition More of the WHERE clause, starting with ` AND`, or nothing. It never holds request text.
     * @param list<int> $bindings  The values for the condition's placeholders.
     */
    private function deleteTrashed(string $event, string $condition, array $bindings): void
    {
        $db     = $this->db();
        $lastId = 0;
        $gone   = [];

        while (true) {
            $rows = $db->query(
                'SELECT id, model_id, sd_entry_id FROM ' . $this->table('hyper_entries') . ' WHERE deleted_at IS NOT NULL AND id > ?' . $condition . ' ORDER BY id LIMIT 500',
                [$lastId, ...$bindings]
            )->getResultArray();
            if ($rows === []) {
                break;
            }
            $lastId = (int) end($rows)['id'];

            // A trash that stopped before StarDust was told is finished here, because nothing will point at the row afterwards.
            foreach ($rows as $row) {
                if ($row['sd_entry_id'] !== null) {
                    $this->engine()->delete((int) $row['sd_entry_id']);
                }
            }

            $ids = implode(',', array_map(static fn (array $row): int => (int) $row['id'], $rows));

            // The entries go first, and only those still in the trash. A restore running at the same moment
            // wins, and its entry keeps its versions because the second statement only takes versions with no entry.
            $entries   = $this->table('hyper_entries');
            $revisions = $this->table('hyper_entry_revisions');
            $this->transact(function () use ($db, $ids, $entries, $revisions): void {
                $db->query("DELETE FROM {$entries} WHERE id IN ($ids) AND deleted_at IS NOT NULL");
                $db->query("DELETE r FROM {$revisions} r LEFT JOIN {$entries} e ON e.id = r.entry_id WHERE r.entry_id IN ($ids) AND e.id IS NULL");
            });

            $this->versions()->bump(array_map(static fn (array $row): int => (int) $row['model_id'], $rows));

            foreach ($rows as $row) {
                // One more id than a delivery names is kept, which is enough to say that the list was cut.
                if (count($gone[(int) $row['model_id']] ?? []) <= Webhooks::MAX_IDS) {
                    $gone[(int) $row['model_id']][] = (int) $row['id'];
                }
            }
        }

        foreach ($gone as $modelId => $entryIds) {
            $this->announce($event, $modelId, $entryIds);
        }
    }

    /**
     * Trash the live entries of the given models, as ModelStore does when it trashes a model.
     *
     * Each entry is trashed as `trash()` does, with its payload copied out of StarDust first.
     */
    public function trashForModels(array $modelIds, int $userId): void
    {
        foreach ($this->ids($modelIds) as $modelId) {
            $trashed = false;
            foreach ($this->entryIdsOf($modelId, false) as $id) {
                $trashed = $this->trashOne($id, $userId, false) !== null || $trashed;
            }

            if ($trashed) {
                $this->versions()->bump([$modelId]);
            }
        }
    }

    /**
     * Bring back the entries of the given models, as ModelStore does when it restores a trashed model.
     *
     * The entries trashed before the model was, come back with it, as they did on StarDust 0.2.
     */
    public function restoreForModels(array $modelIds): void
    {
        foreach ($this->ids($modelIds) as $modelId) {
            $restored = false;
            foreach ($this->entryIdsOf($modelId, true) as $id) {
                $restored = $this->restoreOne($id, false, false) !== null || $restored;
            }

            if ($restored) {
                $this->versions()->bump([$modelId]);
            }
        }
    }

    /**
     * Delete every saved version of an entry except the current one.
     *
     * @return int|null The number of versions deleted, or null when the entry has no versions.
     */
    public function clearHistory(int|string $entryId): ?int
    {
        $id = (int) $entryId;

        // The lock keeps a save from adding a version while the older ones go.
        return $this->locks()->run(NamedLock::forEntry($id), function () use ($id): ?int {
            $db     = $this->db();
            $newest = $db->table('hyper_entry_revisions')->selectMax('id', 'newest')->where('entry_id', $id)->get()->getRow()->newest ?? null;
            if ($newest === null) {
                return null;
            }

            // The current version is the newest one, and it is kept in any case because it may be the only copy of the payload.
            $keep = [(int) $newest];
            $current = $db->table('hyper_entries')->select('current_revision_id')->where('id', $id)->get()->getRow()->current_revision_id ?? null;
            if ($current !== null) {
                $keep[] = (int) $current;
            }

            $db->table('hyper_entry_revisions')->where('entry_id', $id)->whereNotIn('id', array_unique($keep))->delete();

            return $db->affectedRows();
        });
    }

    /**
     * Finish a write that stopped halfway, as `hyper:repair` does.
     *
     * - A live entry whose current version still holds a payload has it compared with StarDust. When StarDust
     *   has the same, the copy is cleared. When it does not, the payload is written again, with a write when the
     *   entry has no StarDust id and an update when it has.
     * - A trashed entry that still has a StarDust id has that row deleted.
     *
     * The entry is left alone when nothing is unfinished.
     *
     * @return string One of `rewritten`, `cleared`, `deleted` and `nothing`.
     *
     * @throws InvalidArgumentException When the payload it holds is not an object.
     */
    public function complete(int $id): string
    {
        return $this->locks()->run(NamedLock::forEntry($id), function () use ($id): string {
            $entry = $this->entryRow($id);
            if ($entry === null) {
                return 'nothing';
            }

            $db = $this->db();

            if ($entry['deleted_at'] !== null) {
                if ($entry['sd_entry_id'] === null) {
                    return 'nothing';
                }

                $this->engine()->delete((int) $entry['sd_entry_id']);
                $db->table('hyper_entries')->where('id', $id)->update(['sd_entry_id' => null]);
                $this->versions()->bump([(int) $entry['model_id']]);

                return 'deleted';
            }

            $current = $this->currentRevision($entry);
            $pending = $current !== null && $current['fields'] !== null;
            if ($entry['sd_entry_id'] !== null && ! $pending) {
                return 'nothing';
            }

            $fields = $this->fieldsOf($current['fields'] ?? null, $this->filterableKinds((int) $entry['model_id']));

            $live =$entry['sd_entry_id'] !== null ? $this->engine()->get((int) $entry['sd_entry_id']) : null;
            // A save that changed only the status leaves the same fields, so the status is compared as well.
            $sameStatus = empty($entry['has_drafts']) || ($live[EntryStatus::FIELD] ?? null) === $this->statusOf($entry);
            if ($live !== null && $sameStatus && EntryStatus::strip($live) == $fields) {
                $db->table('hyper_entry_revisions')->where('id', (int) $current['id'])->update(['fields' => null]);
                $this->versions()->bump([(int) $entry['model_id']]);

                return 'cleared';
            }

            $sdId = $this->push($entry, $fields);
            if ($current === null) {
                $db->table('hyper_entries')->where('id', $id)->update(['sd_entry_id' => $sdId]);
            } else {
                $this->recordLive($id, $sdId, (int) $current['id']);
            }
            $this->versions()->bump([(int) $entry['model_id']]);

            return 'rewritten';
        });
    }

    /**
     * Clean the stored values of a model's filterable fields in the live entries, as a save would have.
     *
     * Entries written before a field became filterable hold a date such as `2025-03-20T10:30`, which StarDust's
     * backfill cannot read, so their index holds no value. Writing the clean value back fills it. The entry is
     * rewritten in place and gets no new version, because only the form of a value changes. An entry holding a value
     * that cannot be read is left as it is and reported.
     *
     * @return array{checked: int, rewritten: int, failed: array<int, string>} The reason for each entry id that could not be cleaned.
     */
    public function normaliseModel(int $modelId): array
    {
        $kinds  = $this->filterableKinds($modelId);
        $drafts = $this->keepsDrafts($modelId);
        $report = ['checked' => 0, 'rewritten' => 0, 'failed' => []];
        if ($kinds === [] && ! $drafts) {
            return $report;
        }

        $lastId = 0;
        while (true) {
            $rows = $this->db()->query(
                'SELECT id FROM ' . $this->table('hyper_entries') . ' WHERE model_id = ? AND deleted_at IS NULL AND sd_entry_id IS NOT NULL AND id > ? ORDER BY id LIMIT 500',
                [$modelId, $lastId]
            )->getResultArray();
            if ($rows === []) {
                break;
            }
            $lastId = (int) end($rows)['id'];

            foreach ($rows as $row) {
                $id = (int) $row['id'];

                try {
                    $changed = $this->locks()->run(NamedLock::forEntry($id), function () use ($id, $kinds, $drafts): ?bool {
                        $entry = $this->entryRow($id);
                        if ($entry === null || $entry['deleted_at'] !== null || $entry['sd_entry_id'] === null) {
                            return null;
                        }

                        $live = $this->engine()->get((int) $entry['sd_entry_id']);
                        if ($live === null) {
                            return null;
                        }

                        $clean = FilterableFields::normalise($live, $kinds);
                        // A model that keeps drafts has the status of every entry in its payload, which is how an entry that was
                        // there before the model took to drafts gets one.
                        if ($drafts) {
                            $clean = EntryStatus::with($clean, (string) $entry['status']);
                        }
                        if (json_encode($clean) === json_encode($live)) {
                            return false;
                        }

                        $this->engine()->update((int) $entry['sd_entry_id'], $clean);
                        $this->db()->table('hyper_entries')->where('id', $id)->update(['payload_bytes' => strlen(Payload::encode((object) EntryStatus::strip($clean)))]);

                        return true;
                    });
                } catch (InvalidArgumentException $e) {
                    $report['failed'][$id] = $e->getMessage();

                    continue;
                }

                if ($changed !== null) {
                    $report['checked']++;
                    $report['rewritten'] += $changed ? 1 : 0;
                }
            }
        }

        if ($report['rewritten'] > 0) {
            $this->versions()->bump([$modelId]);
        }

        return $report;
    }

    /**
     * Change entries one at a time and tell the webhooks once for each model. The entries changed before a failure are told as
     * well, since their change stands.
     *
     * @param list<int>           $ids
     * @param Closure(int): ?int  $change Changes one entry and gives its model id, or null when nothing changed.
     */
    private function eachAndAnnounce(string $event, array $ids, Closure $change): void
    {
        $changed = [];

        try {
            foreach ($ids as $id) {
                $modelId = $change($id);
                if ($modelId !== null) {
                    $changed[$modelId][] = $id;
                }
            }
        } finally {
            foreach ($changed as $modelId => $entryIds) {
                $this->announce($event, $modelId, $entryIds);
            }
        }
    }

    /**
     * Tell the webhooks about entries of one model. It never throws.
     *
     * @param list<int> $entryIds
     */
    private function announce(string $event, int $modelId, array $entryIds): void
    {
        Webhooks::notify($event, Webhooks::entries($modelId, $entryIds, $this->db()), $this->db());
    }

    /**
     * Trash one live entry. An entry that is missing or already in the trash is left as it is.
     *
     * The live payload is copied out of StarDust into the entry's current version first, so the trash view and a
     * restore read HyperCMS rows only.
     *
     * @return int|null The model id when the entry was trashed.
     */
    protected function trashOne(int $id, int $userId, bool $bump = true): ?int
    {
        return $this->locks()->run(NamedLock::forEntry($id), function () use ($id, $userId, $bump): ?int {
            $entry = $this->entryRow($id);
            if ($entry === null || $entry['deleted_at'] !== null) {
                return null;
            }

            $db      = $this->db();
            $now     = $this->now();
            $current = $this->currentRevision($entry);
            $sdId    = $entry['sd_entry_id'] !== null ? (int) $entry['sd_entry_id'] : null;

            // A version that holds a payload already is the one to keep. It is a save that has not reached StarDust yet.
            $copy = $sdId !== null && $current !== null && $current['fields'] === null ? $this->snapshotOf($sdId, $id) : null;

            // Step 1.
            $this->transact(function () use ($db, $id, $userId, $now, $current, $copy): void {
                if ($copy !== null) {
                    $db->table('hyper_entry_revisions')->where('id', (int) $current['id'])->update(['fields' => $copy]);
                }
                $db->table('hyper_entries')->where('id', $id)->update(['deleted_at' => $now, 'deleter_id' => $userId, 'updated_at' => $now]);
            });

            // Step 2.
            if ($sdId !== null) {
                $this->engine()->delete($sdId);
            }

            // Step 3. A trashed entry with a StarDust id is one StarDust has not been told about yet.
            $db->table('hyper_entries')->where('id', $id)->update(['sd_entry_id' => null]);
            if ($bump) {
                $this->versions()->bump([(int) $entry['model_id']]);
            }

            return (int) $entry['model_id'];
        });
    }

    /**
     * Bring one entry back from the trash by writing its snapshot to StarDust as a new entry, because StarDust
     * cannot bring a deleted one back. An entry that is not in the trash is left as it is.
     *
     * @param bool $needsModel Leave the entry in the trash when its model is trashed or gone.
     *
     * @return int|null The model id when the entry was restored.
     */
    protected function restoreOne(int $id, bool $needsModel, bool $bump = true): ?int
    {
        return $this->locks()->run(NamedLock::forEntry($id), function () use ($id, $needsModel, $bump): ?int {
            $entry = $this->entryRow($id);
            if ($entry === null || $entry['deleted_at'] === null) {
                return null;
            }
            if ($entry['found_model_id'] === null || ($needsModel && $entry['model_deleted_at'] !== null)) {
                return null;
            }

            $db      = $this->db();
            $now     = $this->now();
            $current = $this->currentRevision($entry);
            $text    = $current['fields'] ?? null;
            $fields  = $this->fieldsOf($text, $this->filterableKinds((int) $entry['model_id']));

            // Registered before anything changes, so a failure here leaves the entry in the trash.
            $sdModelId = $entry['sd_model_id'] !== null ? (int) $entry['sd_model_id'] : $this->models()->ensureRegistered((int) $entry['model_id']);
            $fields    = $this->withStatus($fields, $entry);

            // Step 1. Live again, with no StarDust id until step 3, so lists skip it.
            $restored = $this->transact(function () use ($db, $id, $now, $text): bool {
                $db->table('hyper_entries')->where('id', $id)->where('deleted_at IS NOT NULL', null, false)->update([
                    'deleted_at'    => null,
                    'sd_entry_id'   => null,
                    'updated_at'    => $now,
                    'payload_bytes' => strlen((string) ($text ?? '{}')),
                ]);

                return $db->affectedRows() > 0;
            });
            if (! $restored) {
                return null;
            }

            // Step 2.
            $sdId = $this->engine()->write($sdModelId, $fields);

            // Step 3.
            if ($current === null) {
                $db->table('hyper_entries')->where('id', $id)->update(['sd_entry_id' => $sdId]);
            } else {
                $this->recordLive($id, $sdId, (int) $current['id']);
            }
            if ($bump) {
                $this->versions()->bump([(int) $entry['model_id']]);
            }

            return (int) $entry['model_id'];
        });
    }

    /**
     * The ids of the live or the trashed entries of a model.
     *
     * @return list<int>
     */
    protected function entryIdsOf(int $modelId, bool $trashed): array
    {
        return array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->db()->query(
                'SELECT id FROM ' . $this->table('hyper_entries') . ' WHERE model_id = ? AND deleted_at IS ' . ($trashed ? 'NOT ' : '') . 'NULL ORDER BY id',
                [$modelId]
            )->getResultArray()
        );
    }

    /**
     * @return list<int>
     */
    protected function ids(array $ids): array
    {
        return array_values(array_filter(array_unique(array_map('intval', $ids)), static fn (int $id): bool => $id > 0));
    }

    /**
     * Turn what the admin sent as `fields` into the text a version stores and the array StarDust takes.
     *
     * The older list, `[{"id":"title","value":"x"}]`, becomes the object `{"title":"x"}`. Nothing at all, `""`,
     * `[]` and `{}` are a blank entry, which StarDust holds as `[]` and a version holds as `{}`.
     *
     * The values of the filterable fields of the model are cleaned first, as `FilterableFields::value()` does, so
     * StarDust never refuses one. Every other field is written as it came.
     *
     * @param array<string, string> $kinds The filterable fields of the entry's model.
     *
     * @return array{0: string, 1: array<string, mixed>}
     *
     * @throws InvalidArgumentException When the text is not an object or a list that can become one, a key
     *                                  is empty or longer than StarDust accepts, or a filterable value cannot be read.
     */
    protected function payload(mixed $raw, array $kinds = []): array
    {
        if (is_array($raw) || $raw instanceof stdClass) {
            $raw = json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        }
        if ($raw !== null && ! is_string($raw)) {
            throw new InvalidArgumentException('The `fields` of an entry must be a JSON object.');
        }
        if (Payload::isBlank($raw)) {
            return ['{}', []];
        }

        $data = json_decode($raw);
        if (is_array($data)) {
            $data = Payload::keyValue($raw);
            if (! $data instanceof stdClass) {
                throw new InvalidArgumentException('The `fields` of an entry must be a JSON object, or a list of id and value pairs.');
            }
        }
        if (! $data instanceof stdClass) {
            throw new InvalidArgumentException('The `fields` of an entry must be a JSON object.');
        }

        foreach (array_keys((array) $data) as $key) {
            if ((string) $key === '' || strlen((string) $key) > Preflight::MAX_FIELD_BYTES) {
                throw new InvalidArgumentException('A field id must be between 1 and ' . Preflight::MAX_FIELD_BYTES . ' bytes long.');
            }
        }

        foreach ($kinds as $id => $kind) {
            if (property_exists($data, (string) $id)) {
                $data->{(string) $id} = FilterableFields::value((string) $id, $kind, $data->{(string) $id});
            }
        }

        $text   = Payload::encode($data);
        $fields = json_decode($text, true);

        // StarDust takes the fields as a PHP array and stores a list as a JSON array, so field ids that are
        // exactly 0, 1, 2 and so on would come back as a list with no field names. Refuse them instead.
        if ($fields !== [] && array_is_list($fields)) {
            throw new InvalidArgumentException('Field ids cannot be only the numbers 0, 1, 2 and so on in order, because StarDust would store them as a list. Rename one of them.');
        }

        return [$text, $fields];
    }

    /**
     * Let the modules change the values of a save before it is written. Every way of saving an entry passes here, so a rule of
     * a module about who may write a field holds for the form, a restored version, the API and an import alike.
     *
     * @param array<string, mixed> $fields
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    protected function screened(int $modelId, string $text, array $fields): array
    {
        $save = new EntryBeforeSave($modelId, $fields);
        service('slots')->fill(Slots::ENTRY_BEFORE_SAVE, $save);
        $changes = $save->changes();
        if ($changes === []) {
            return [$text, $fields];
        }

        // Only the fields that changed are replaced, so the rest keep the shape they were parsed in.
        $data = json_decode($text);
        foreach ($changes as $id => $value) {
            $data->{$id} = $value;
        }
        $text = Payload::encode($data);

        return [$text, json_decode($text, true)];
    }

    /**
     * Read the stored text of a version as the array StarDust takes, with a missing text as a blank entry.
     *
     * @return array<string, mixed>
     *
     * @param array<string, string> $kinds The filterable fields of the entry's model, whose values are cleaned.
     *
     * @throws InvalidArgumentException When the text cannot be made into an object or a filterable value cannot be read.
     */
    protected function fieldsOf(?string $text, array $kinds = []): array
    {
        return $this->payload($text, $kinds)[1];
    }

    /**
     * The status a save gives an entry.
     *
     * A model that does not keep drafts has only published entries, whatever is asked. For one that does, a status that is
     * asked for must be a real one, and no status keeps `$fallback`.
     *
     * @param array<string, mixed> $row      The model, or the entry with `has_drafts` of its model.
     * @param string               $fallback The status when none is asked for.
     *
     * @throws InvalidArgumentException When the status is not `published` or `draft`.
     */
    protected function statusFor(array $row, mixed $asked, string $fallback): string
    {
        if (empty($row['has_drafts'])) {
            return EntryStatus::PUBLISHED;
        }
        if ($asked === null || $asked === '') {
            return $fallback;
        }
        if (! EntryStatus::isValid($asked)) {
            throw new InvalidArgumentException('The status of an entry must be `published` or `draft`.');
        }

        return $asked;
    }

    /**
     * The status an entry row holds, which is `published` for a model that does not keep drafts.
     *
     * @param array<string, mixed> $entry
     */
    protected function statusOf(array $entry): string
    {
        return ! empty($entry['has_drafts']) && EntryStatus::isValid($entry['status'] ?? null) ? (string) $entry['status'] : EntryStatus::PUBLISHED;
    }

    /**
     * The fields with the status of the entry written into them, for a model that keeps drafts.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $entry  The entry row with `has_drafts` of its model.
     *
     * @return array<string, mixed>
     */
    protected function withStatus(array $fields, array $entry): array
    {
        return empty($entry['has_drafts']) ? $fields : EntryStatus::with($fields, $this->statusOf($entry));
    }

    /**
     * Write the status of an entry and, when it has just been published, when. Runs inside the caller's transaction.
     *
     * @param string $before The status the entry had.
     */
    protected function recordStatus(int $id, string $status, string $before, string $now): void
    {
        $columns = ['status' => $status];
        if ($status === EntryStatus::PUBLISHED && $before !== EntryStatus::PUBLISHED) {
            $columns['published_at'] = $now;
        }

        $this->db()->table('hyper_entries')->where('id', $id)->update($columns);
    }

    /**
     * Whether a model keeps drafts, which means its entries carry their status in StarDust.
     */
    protected function keepsDrafts(int $modelId): bool
    {
        return (bool) ($this->db()->table('hyper_models')->select('has_drafts')->where('id', $modelId)->get()->getRow()->has_drafts ?? 0);
    }

    /**
     * The filterable fields of a model and the StarDust type each is indexed as.
     *
     * @return array<string, string>
     */
    protected function filterableKinds(int $modelId): array
    {
        $row = $this->db()->table('hyper_models')->select('fields')->where('id', $modelId)->get()->getRow();

        return FilterableFields::read($row->fields ?? null)['fields'];
    }

    /**
     * Give StarDust the payload and return the StarDust id the entry now has.
     *
     * An entry that has none is written. An entry StarDust no longer finds is written again, and gets the new id.
     *
     * @param array<string, mixed> $entry  The `hyper_entries` row with `sd_model_id` of its model.
     * @param array<string, mixed> $fields
     */
    protected function push(array $entry, array $fields): int
    {
        $fields = $this->withStatus($fields, $entry);

        if ($entry['sd_entry_id'] !== null) {
            try {
                $this->engine()->update((int) $entry['sd_entry_id'], $fields);

                return (int) $entry['sd_entry_id'];
            } catch (EntryNotFoundException) {
                log_message('warning', 'StarDust has no live entry {sd} for entry {id}, so it is written again.', ['sd' => $entry['sd_entry_id'], 'id' => $entry['id']]);
            }
        }

        $sdModelId = $entry['sd_model_id'] !== null ? (int) $entry['sd_model_id'] : $this->models()->ensureRegistered((int) $entry['model_id']);

        return $this->engine()->write($sdModelId, $fields);
    }

    /**
     * Read the live payload of an entry from StarDust as the text a version stores.
     *
     * StarDust not having it leaves nothing to keep, so the version is blank.
     */
    protected function snapshotOf(int $sdEntryId, int $entryId): string
    {
        $live = $this->engine()->get($sdEntryId);
        if ($live === null) {
            log_message('warning', 'StarDust holds no live payload for entry {id}, so its saved version is blank.', ['id' => $entryId]);

            return '{}';
        }

        // A version holds what the person saved, and the status field is only StarDust's copy of the status.
        return Payload::encode((object) EntryStatus::strip($live));
    }

    /**
     * Add a version holding the text, make it the entry's current one, and stamp who saved it and when.
     * Runs inside the caller's transaction.
     *
     * @return int The id of the new version.
     */
    protected function supersede(int $entryId, int $userId, string $text, string $now): int
    {
        $revisionId = $this->insertRevision($entryId, $text, $userId, $now);

        $this->db()->table('hyper_entries')->where('id', $entryId)->update([
            'current_revision_id' => $revisionId,
            'editor_id'           => $userId,
            'updated_at'          => $now,
            'payload_bytes'       => strlen($text),
        ]);

        return $revisionId;
    }

    protected function insertRevision(int $entryId, ?string $text, int $userId, string $now): int
    {
        $this->db()->table('hyper_entry_revisions')->insert([
            'entry_id'   => $entryId,
            'fields'     => $text,
            'creator_id' => $userId,
            'created_at' => $now,
        ]);

        return (int) $this->db()->insertID();
    }

    /**
     * Step 3 of a write that leaves the entry live. StarDust has the payload, so the entry records its id and
     * its version stops holding a copy.
     */
    protected function recordLive(int $entryId, int $sdEntryId, int $revisionId): void
    {
        $db = $this->db();

        $this->transact(function () use ($db, $entryId, $sdEntryId, $revisionId): void {
            $db->table('hyper_entries')->where('id', $entryId)->update(['sd_entry_id' => $sdEntryId]);
            $db->table('hyper_entry_revisions')->where('id', $revisionId)->update(['fields' => null]);
        });
    }

    /**
     * The `hyper_entries` row of an entry with the StarDust id of its model, or null.
     *
     * @return array<string, mixed>|null
     */
    protected function entryRow(int $id): ?array
    {
        return $this->db()->query(
            'SELECT e.*, m.sd_model_id, m.has_drafts, m.deleted_at AS model_deleted_at, m.id AS found_model_id
            FROM ' . $this->table('hyper_entries') . ' e LEFT JOIN ' . $this->table('hyper_models') . ' m ON m.id = e.model_id
            WHERE e.id = ?',
            [$id]
        )->getRowArray();
    }

    /**
     * The current version of an entry, or null when it points at none.
     *
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>|null
     */
    protected function currentRevision(array $entry): ?array
    {
        if ($entry['current_revision_id'] === null) {
            return null;
        }

        return $this->db()->table('hyper_entry_revisions')->where('id', (int) $entry['current_revision_id'])->get()->getRowArray();
    }

    /**
     * The username of a person, or null when there is none of that id.
     */
    protected function userName(int|string|null $userId): ?string
    {
        if ($userId === null) {
            return null;
        }

        $users = (new EntryRows($this->db()))->users();
        $row   = $this->db()->table($users['table'])->select($users['name'] . ' AS name')->where($users['id'], $userId)->get()->getRow();

        return $row === null || $row->name === null ? null : (string) $row->name;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws LookupException When there is no such model.
     */
    protected function model(int $modelId): array
    {
        $row = $this->db()->table('hyper_models')->select('id, sd_model_id, has_drafts, deleted_at')->where('id', $modelId)->get()->getRowArray();
        if ($row === null) {
            throw new LookupException("Model $modelId does not exist.");
        }

        return $row;
    }

    protected function now(): string
    {
        return Time::now()->toDateTimeString();
    }

    protected function table(string $name): string
    {
        return $this->db()->prefixTable($name);
    }

    protected function db(): BaseConnection
    {
        return $this->db ??= db_connect();
    }

    protected function engine(): EntryEngine
    {
        return $this->engine ??= new StarDustEntries(service('stardust'), (int) config('HyperEngine')->tenantId);
    }

    protected function versions(): WriteVersions
    {
        return $this->versions ??= new WriteVersions($this->db());
    }

    protected function locks(): NamedLock
    {
        return $this->locks ??= new NamedLock($this->db());
    }

    protected function models(): ModelStore
    {
        return $this->models ??= new ModelStore($this->db(), null, $this->versions(), $this->locks(), $this);
    }

    private function notPorted(string $method): LogicException
    {
        return new LogicException(static::class . '::' . $method . '() is not ported to StarDust 0.3 yet.');
    }
}
