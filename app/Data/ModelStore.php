<?php

namespace App\Data;

use App\Libraries\SortColumn;
use CodeIgniter\Database\Exceptions\DatabaseException;
use InvalidArgumentException;
use StarDust\Models\ModelDataModel;
use StarDust\Models\ModelsModel;
use StarDust\Services\ModelsManager;

/**
 * The one place that reads and writes models.
 *
 * Controllers call this class and never touch StarDust themselves, so the engine
 * behind it can change without editing every controller.
 */
class ModelStore
{
    public function __construct(
        private ModelsModel $models,
        private ModelDataModel $modelData,
        private ModelsManager $manager,
    ) {
    }

    /**
     * Read one live model as a row with StarDust's own column names, or false when there is none.
     *
     * The edit form uses this row. `find()` returns the row with the legacy names the lists use.
     */
    public function findArray(int $id): array|false
    {
        return $this->manager->find($id);
    }

    /**
     * Create a model and return its id.
     *
     * @throws InvalidArgumentException When the fields are not a JSON list of fields with an `id` and a `type`.
     */
    public function create(array $data, int $userId): int
    {
        $this->checkFields($data['fields'] ?? null);

        return $this->manager->create($data, $userId);
    }

    /**
     * Save a new version of a model.
     *
     * @throws InvalidArgumentException When the fields are not a JSON list of fields with an `id` and a `type`.
     */
    public function update(int $id, array $data, int $userId): void
    {
        if (array_key_exists('fields', $data)) {
            $this->checkFields($data['fields']);
        }

        $this->manager->update($id, $data, $userId);
    }

    /**
     * Move models to the trash.
     */
    public function trash(array $ids, int $userId): void
    {
        $this->manager->deleteModels($ids, $userId);
    }

    /**
     * Read the trashed models among the given ids.
     */
    public function trashed(array $ids): array|false
    {
        return $this->manager->findDeletedModels($ids);
    }

    /**
     * Count the models in the trash.
     */
    public function countTrashed(): int|string
    {
        return $this->manager->countDeleted();
    }

    /**
     * Delete every trashed model for good, with its entries and all saved versions.
     *
     * StarDust's own purge is not used. From 0.2.0-alpha.4 it skips a model that has entries, trashed ones
     * included, and takes 100 models at a time. Before that it also removed the trashed entries of live models.
     */
    public function emptyTrash(): void
    {
        $ids = array_column($this->models->onlyDeleted()->select('id')->findAll(), 'id');
        if ($ids === []) {
            return;
        }

        $db      = $this->models->db;
        $entries = $db->table('entries')->select('id')->whereIn('model_id', $ids)->getCompiledSelect();

        $db->transStart();
        $db->table('entry_data')->where("entry_id IN ($entries)", null, false)->delete();
        $db->table('entries')->whereIn('model_id', $ids)->delete();
        $db->table('model_data')->whereIn('model_id', $ids)->delete();
        $db->table('models')->whereIn('id', $ids)->delete();
        $db->transComplete();

        // Without DBDebug a failed query does not throw, and the screen must not report success.
        if ($db->transStatus() === false) {
            throw new DatabaseException($db->error()['message'] ?: 'The models trash could not be emptied.');
        }
    }

    /**
     * Bring models back from the trash.
     */
    public function restore(array $ids): void
    {
        $this->manager->restore($ids);
    }

    /**
     * Delete every saved version of a model except the newest, for good.
     *
     * @return int|null The number of versions deleted, or null when the model has no versions.
     */
    public function clearHistory(int|string $modelId): ?int
    {
        $newest = $this->modelData
            ->select('id')
            ->where('model_id', $modelId)
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRow();

        if (empty($newest)) {
            return null;
        }

        $this->modelData
            ->where('model_id', $modelId)
            ->where('id !=', $newest->id)
            ->delete(purge: true);

        return $this->modelData->db->affectedRows();
    }

    /**
     * Tell whether a live model with this id exists. A trashed model does not count.
     */
    public function exists(int|string $id): bool
    {
        return !empty($this->models->where('id', $id)->findAll());
    }

    /**
     * Read the groups that may open each model, keyed by model id. Trashed models are included,
     * because their entries can still show up in a trash view.
     *
     * @return array<int, list<string>>
     */
    public function userGroups(): array
    {
        $map = [];
        foreach ([false, true] as $onlyTrashed) {
            $rows = $this->models->stardust($onlyTrashed)->withLegacyAliases(true)->get()->getResultArray();
            foreach ($rows as $row) {
                $groups = json_decode($row['user_groups'] ?? '[]', true);
                $map[(int) $row['id']] = is_array($groups) ? array_values($groups) : [];
            }
        }

        return $map;
    }

    /**
     * Compile the SQL that reads every live model as a flat table, without running it.
     *
     * The syntax processor wraps this SQL as a subquery so a form field can list models.
     */
    public function compiledSelect(): string
    {
        return $this->models->stardust()->getCompiledSelect();
    }

    /**
     * Read every live model as rows with StarDust's own column names.
     */
    public function allArray(): array
    {
        return $this->manager->get();
    }

    /**
     * Read every live model as an array of rows.
     */
    public function all(): array
    {
        return $this->models->stardust()->withLegacyAliases(true)->get()->getResultArray();
    }

    /**
     * Read one live model, or null when there is none.
     */
    public function find(int|string $id): ?object
    {
        return $this->models->stardust()->withLegacyAliases(true)->where('id', $id)->get()->getRow();
    }

    /**
     * Refuse fields that StarDust cannot use. From 0.2.0-alpha.4 it throws on them, and earlier versions
     * saved them and failed later, when the columns were built.
     */
    private function checkFields(mixed $json): void
    {
        $fields = json_decode((string) $json, true);
        $usable = is_array($fields);

        foreach ($usable ? $fields : [] as $field) {
            $usable = $usable && is_array($field) && is_scalar($field['id'] ?? null) && is_scalar($field['type'] ?? null);
        }

        if (! $usable) {
            throw new InvalidArgumentException(lang('Admin.modelFieldsNeedIdAndType'));
        }
    }

    /**
     * Answer one DataTables request for the list of models.
     *
     * @param array $post The POST values DataTables sent (draw, start, length, search, order, columns, trash).
     * @param array $hiddenIds Models the caller may not read. They are left out of the rows and the counts.
     * @return array The DataTables response with draw, recordsTotal, recordsFiltered and data.
     */
    public function dataTable(array $post, array $hiddenIds = []): array
    {
        $draw = $post['draw'] ?? 1;
        $start = $post['start'] ?? null;
        $length = $post['length'] ?? -1;
        $search = $post['search']['value'] ?? '';
        $order = $post['order'] ?? null;
        $columns = $post['columns'] ?? null;
        $trash = $post['trash'] ?? false;

        // The trash view lists deleted models.
        if (!$trash || $trash == 'false') {
            $builder = $this->models->stardust()->withLegacyAliases(true);
        } else {
            $builder = $this->models->stardust(true)->withLegacyAliases(true);
        }

        if (!empty($hiddenIds)) {
            $builder->whereNotIn('id', $hiddenIds);
        }

        $totalRecords = $builder->countAllResults(false);

        if (!empty($search)) {
            $builder->groupStart();
            $builder->like('name', esc($search));
            $builder->orLike('fields', esc($search));
            $builder->orLike('created_by', esc($search));
            $builder->groupEnd();
        }

        $recordsFiltered = $builder->countAllResults(false);

        // DataTables sends the column index and direction, and the columns array names the
        // column. Only a plain column name may reach the query.
        $orderColumn = !empty($order) ? ($columns[$order[0]['column'] ?? 0]['data'] ?? null) : null;
        if (SortColumn::isSafe($orderColumn)) {
            $builder->orderBy($orderColumn, $order[0]['dir'] ?? '');
        } else {
            $builder->orderBy('date_modified', 'DESC');
        }

        // A length of -1 means no limit.
        if ($length != -1) {
            $builder->limit(intval($length), intval($start));
        }

        return [
            'draw' => intval($draw),
            'recordsTotal' => $totalRecords,
            'recordsFiltered' => $recordsFiltered,
            'data' => $builder->get()->getResultArray(),
        ];
    }

    /**
     * Answer one DataTables request for the saved versions of models.
     *
     * The default order names a column that the select does not have, so a request
     * without an order fails with a database error, as it did before this class existed.
     *
     * @param array $post The POST values DataTables sent (id, draw, start, length, search, order, columns).
     * @return array The DataTables response with draw, recordsTotal, recordsFiltered and data.
     */
    public function versionsDataTable(array $post): array
    {
        $modelId = $post['id'] ?? null;
        $draw = $post['draw'] ?? 1;
        $start = $post['start'] ?? null;
        $length = $post['length'] ?? -1;
        $search = $post['search']['value'] ?? '';
        $order = $post['order'] ?? null;
        $columns = $post['columns'] ?? null;

        $builder = $this->modelData->stardust()->withLegacyAliases(true);

        $totalRecords = $builder->countAllResults(false);

        if (!empty($modelId)) {
            $builder->where('id', $modelId);
        }

        if (!empty($search)) {
            $builder->groupStart();
            $builder->like('name', esc($search));
            $builder->orLike('fields', esc($search));
            $builder->orLike('created_by', esc($search));
            $builder->groupEnd();
        }

        $recordsFiltered = $builder->countAllResults(false);

        $orderColumn = !empty($order) ? ($columns[$order[0]['column'] ?? 0]['data'] ?? null) : null;
        if (SortColumn::isSafe($orderColumn)) {
            $builder->orderBy($orderColumn, $order[0]['dir'] ?? '');
        } else {
            // Newest version first. The versions list has no `date_modified` column.
            $builder->orderBy('data_id', 'DESC');
        }

        if ($length != -1) {
            $builder->limit(intval($length), intval($start));
        }

        return [
            'draw' => intval($draw),
            'recordsTotal' => $totalRecords,
            'recordsFiltered' => $recordsFiltered,
            'data' => $builder->get()->getResultArray(),
        ];
    }
}
