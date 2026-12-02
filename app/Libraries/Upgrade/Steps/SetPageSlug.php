<?php

namespace App\Libraries\Upgrade\Steps;

use App\Data\IndexingFailed;
use App\Data\ModelStore;
use App\Libraries\Upgrade\ConversionStep;
use App\Libraries\Upgrade\SchemaStore;
use App\Modules\Modules;
use CodeIgniter\Database\BaseConnection;
use InvalidArgumentException;

/**
 * Step 9. Names the address of a page as the slug field of the page model, so the content API finds a page by `slug/about`.
 *
 * A model made from the blueprint now gets the slug field when it is made, and this gives the same to the page model a site
 * already has. A model that has a slug field is left alone, and so is one whose address field cannot be a slug field, which the
 * report names.
 */
final class SetPageSlug implements ConversionStep
{
    private const FIELD = 'hyper_page_url';

    public function __construct(
        private readonly BaseConnection $db,
        private readonly ModelStore $models,
        private readonly Modules $modules,
    ) {
    }

    public function number(): int
    {
        return 9;
    }

    public function name(): string
    {
        return 'Name the address of a page as its slug';
    }

    public function run(SchemaStore $store, bool $dryRun, ?float $deadline = null): array
    {
        if (! isset($this->modules->all()['PagingSystem'])) {
            return ['changed' => 0, 'problems' => ['The page module is not active, so the page model was not given a slug field.']];
        }

        $id  = $this->modules->modelOf('PagingSystem', 'page');
        $row = $id === null ? false : $this->models->findArray($id);
        if (! is_array($row) || (string) ($row['slug_field'] ?? '') !== '') {
            return ['changed' => 0, 'problems' => []];
        }

        if ($dryRun) {
            return ['changed' => 1, 'problems' => []];
        }

        $userId = (int) $this->db->table('hyper_models')->select('creator_id')->where('id', $id)->get()->getRow('creator_id');

        try {
            $this->models->update($id, [
                'name'        => (string) $row['name'],
                'group'       => $row['group'] ?? null,
                'icon'        => $row['icon'] ?? null,
                'user_groups' => $row['user_groups'] ?? null,
                'label_field' => $row['label_field'] ?? null,
                'fields'      => (string) $row['fields'],
                'slug_field'  => self::FIELD,
            ], $userId);
        } catch (IndexingFailed $e) {
            // The model is saved. Indexing starts when the tick can.
            return ['changed' => 1, 'problems' => ["Model $id was saved but indexing could not start yet: " . $e->getMessage()]];
        } catch (InvalidArgumentException $e) {
            return ['changed' => 0, 'problems' => ["The page model $id was not given a slug field. " . $e->getMessage()]];
        }

        return ['changed' => 1, 'problems' => []];
    }
}
