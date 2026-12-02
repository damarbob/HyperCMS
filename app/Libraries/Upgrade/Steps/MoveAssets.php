<?php

namespace App\Libraries\Upgrade\Steps;

use App\Data\Entries\EntryEngine;
use App\Data\Entries\EntryStatus;
use App\Data\Files;
use App\Data\WriteVersions;
use App\Libraries\Upgrade\Convert\SiteAssets;
use App\Libraries\Upgrade\ConversionStep;
use App\Libraries\Upgrade\SchemaStore;
use App\Modules\Modules;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Settings\Settings;
use PagingSystem\Libraries\SiteSettings;

/**
 * Step 8. Moves the scripts and style sheets that every page loads out of the asset model and into the settings of the site.
 *
 * Each live entry of the asset model becomes a row of the settings, and a file of the media library becomes its address. The
 * asset model and its entries are left as they are, so nothing is lost and the step can be run again, which adds only the
 * rows the settings lack.
 */
final class MoveAssets implements ConversionStep
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Modules $modules,
        private readonly Settings $settings,
        private readonly EntryEngine $engine,
        private readonly WriteVersions $versions,
        private readonly Files $files,
    ) {
    }

    public function number(): int
    {
        return 8;
    }

    public function name(): string
    {
        return 'Move the scripts and style sheets into the site settings';
    }

    public function run(SchemaStore $store, bool $dryRun, ?float $deadline = null): array
    {
        if (! isset($this->modules->all()['PagingSystem'])) {
            return ['changed' => 0, 'problems' => ['The page module is not active, so its scripts and style sheets were not moved.']];
        }

        $model = $this->modules->modelOf('PagingSystem', 'asset');
        if ($model === null) {
            return ['changed' => 0, 'problems' => []];
        }

        $problems = [];
        $site     = SiteSettings::read($this->settings);
        $found    = SiteAssets::from($this->read($model, $problems), fn (int $id): string => $this->address($id), $site->assets);
        $problems = [...$problems, ...$found['problems']];

        if ($dryRun || $found['added'] === 0) {
            return ['changed' => $found['added'], 'problems' => $problems];
        }

        $values           = get_object_vars($site);
        $values['assets'] = $found['assets'];
        $new              = SiteSettings::from($values);
        $new->save($this->settings);
        if ($new->problems() !== []) {
            $problems[] = 'The site settings now hold something their form refuses, such as an address that does not start with a slash or http. Open them and save once it is fixed.';
        }

        $this->versions->bumpGlobal();

        return ['changed' => $found['added'], 'problems' => $problems];
    }

    private function address(int $id): string
    {
        $file = $this->files->find($id);

        return $file === null ? '' : '/' . Files::path($file);
    }

    /**
     * The live entries of a model.
     *
     * @param list<string> $problems
     *
     * @return list<array{id: int, published: bool, fields: array<string, mixed>}>
     */
    private function read(int $model, array &$problems): array
    {
        $rows = $this->db->query('SELECT id, sd_entry_id, status FROM ' . $this->db->prefixTable('hyper_entries') . ' WHERE model_id = ? AND deleted_at IS NULL ORDER BY id', [$model])->getResultArray();

        $entries = [];
        foreach ($rows as $row) {
            $live = $row['sd_entry_id'] === null ? null : $this->engine->get((int) $row['sd_entry_id']);
            if ($live === null) {
                $problems[] = "Entry {$row['id']} could not be read, so it was left as it is. Run hyper:repair and look at it.";

                continue;
            }
            $entries[] = ['id' => (int) $row['id'], 'published' => $row['status'] === EntryStatus::PUBLISHED, 'fields' => EntryStatus::strip($live)];
        }

        return $entries;
    }
}
