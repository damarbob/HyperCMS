<?php

namespace App\Libraries\Upgrade\Steps;

use App\Data\Entries\EntryEngine;
use App\Data\Entries\EntryStatus;
use App\Data\EntryStore;
use App\Data\Grants;
use App\Data\IndexingFailed;
use App\Data\ModelStore;
use App\Data\WriteVersions;
use App\Libraries\Upgrade\Convert\PageParts;
use App\Libraries\Upgrade\ConversionStep;
use App\Libraries\Upgrade\SchemaStore;
use App\Modules\Blueprints;
use App\Modules\Modules;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Settings\Settings;
use PagingSystem\Config\PagingSystem as PagingConfig;
use PagingSystem\Libraries\SiteSettings;

/**
 * Step 7. Takes the parts of the pages out of the page model.
 *
 * Headers and footers are copied into the part model and become the defaults of the site, so every page shows what it
 * showed. Head parts become the head code of the site, and the tags of the meta model become its meta tags and default
 * description. The originals go to the trash. The page model then gets a description, a header and a footer, and loses
 * the attachment field and the component list. The values entries hold for those two stay stored.
 *
 * A page model without the attachment field has nothing to split, so the field is removed last and a run that stopped
 * early starts again. What is already done is found and not made twice.
 */
final class SplitPaging implements ConversionStep
{
    private const ADDED   = ['page_description', 'page_header', 'page_footer'];
    private const REMOVED = [PageParts::FIELD, 'hyper_component_elements'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly ModelStore $models,
        private readonly Modules $modules,
        private readonly Settings $settings,
        private readonly EntryEngine $engine,
        private readonly EntryStore $entries,
        private readonly Grants $grants,
        private readonly WriteVersions $versions,
    ) {
    }

    public function number(): int
    {
        return 7;
    }

    public function name(): string
    {
        return 'Give the pages their headers and footers';
    }

    public function run(SchemaStore $store, bool $dryRun, ?float $deadline = null): array
    {
        $nothing = ['changed' => 0, 'problems' => []];
        if (! isset($this->modules->all()['PagingSystem'])) {
            return ['changed' => 0, 'problems' => ['The page module is not active, so headers and footers were not moved.']];
        }

        $pageModel = $this->modules->modelOf('PagingSystem', 'page');
        if ($pageModel === null || ! in_array(PageParts::FIELD, array_column($this->fieldsOf($pageModel), 'id'), true)) {
            return $nothing;
        }

        $problems = [];
        $userId   = (int) $this->db->table('hyper_models')->select('creator_id')->where('id', $pageModel)->get()->getRow('creator_id');
        $entries  = $this->read($pageModel, $problems);
        $sorted   = PageParts::sort($entries);
        $site     = SiteSettings::read($this->settings);

        $metaModel = $this->modules->modelOf('PagingSystem', 'meta');
        $meta      = PageParts::meta($site->description, $site->meta, $metaModel === null ? [] : $this->read($metaModel, $problems));
        foreach ($meta['left'] as $id) {
            $problems[] = "Entry $id is a second description, so it was not moved into the settings.";
        }

        $old     = [...$sorted['header'], ...$sorted['footer'], ...$sorted['head']];
        $changed = count($old) + count($sorted['unattached']) + (count($meta['meta']) - count($site->meta)) + 1;
        if ($dryRun) {
            return ['changed' => $changed, 'problems' => $problems];
        }

        $partModel = $this->partModel($pageModel, $userId, $problems);

        $values = get_object_vars($site);
        foreach (['header' => 'defaultHeader', 'footer' => 'defaultFooter'] as $kind => $setting) {
            $shown = array_values(array_filter($sorted[$kind], static fn (array $entry): bool => $entry['published']));
            if ($shown !== []) {
                $id = $this->part($partModel, PageParts::join($shown, $kind), EntryStatus::PUBLISHED, $userId);
                $values[$setting] ??= $id;
                if (count($shown) > 1) {
                    $problems[] = count($shown) . " {$kind}s were shown on every page, so they were joined into one, entry $id. Check how it looks in the editor.";
                }
            }
            // A draft was not shown, so each is copied on its own and stays a draft.
            foreach ($sorted[$kind] as $entry) {
                if (! $entry['published']) {
                    $this->part($partModel, PageParts::join([$entry], $kind), EntryStatus::DRAFT, $userId);
                }
            }
        }

        foreach ($sorted['head'] as $entry) {
            if (! $entry['published']) {
                $problems[] = "Entry {$entry['id']} was a head part kept as a draft. It is in the trash and not in the head code.";
            }
        }

        $values['headCode']    = PageParts::headCode($site->headCode, $sorted['head']);
        $values['description'] = $meta['description'];
        $values['meta']        = $meta['meta'];
        $values['homePage'] ??= $this->homeAmong($entries);

        $new = SiteSettings::from($values);
        // Saved before anything goes to the trash, so a run that stops here has lost nothing the site shows.
        $new->save($this->settings);
        if ($new->problems() !== []) {
            $problems[] = 'The site settings now hold something their form refuses, such as a long head code or an unusual meta name. Open them and save once it is fixed.';
        }

        if ($old !== []) {
            $this->entries->trash(array_column($old, 'id'), $userId);
        }

        $this->draft($pageModel, $sorted['unattached'], $userId, $problems);
        $this->reshape($pageModel, $partModel, $userId, $problems);

        $this->versions->bump([$pageModel, $partModel]);
        $this->versions->bumpGlobal();

        return ['changed' => $changed, 'problems' => $problems];
    }

    /**
     * The part model, chosen or made. One that holds nothing yet is open to whoever could work on the pages, because the
     * headers and footers were among them.
     *
     * @param list<string> $problems
     */
    private function partModel(int $pageModel, int $userId, array &$problems): int
    {
        $blueprints = new Blueprints($this->models, $this->modules);
        $blueprint  = $blueprints->find('PagingSystem', 'part');
        $page       = $this->models->findArray($pageModel);

        if ($blueprints->fitting('PagingSystem', $blueprint) === []) {
            $id = $blueprints->make('PagingSystem', $blueprint, $userId, $page['group'] ?? null);
        } else {
            $id = $blueprints->ensure('PagingSystem', $blueprint, $userId);
        }

        if ($this->db->table('hyper_entries')->where('model_id', $id)->countAllResults() === 0) {
            $access = $this->grants->forModel($id);
            foreach ($this->grants->forModel($pageModel) as $role => $actions) {
                $access[$role] = array_values(array_unique([...($access[$role] ?? []), ...$actions]));
            }
            $this->grants->setForModel($id, $access);
        }

        if (! empty($page['has_drafts'])) {
            $this->save($id, ['has_drafts' => 1], $userId, $problems);
        }

        return $id;
    }

    /**
     * The entry of the part model that holds these values, made when there is none.
     *
     * @param array<string, string> $values
     */
    private function part(int $model, array $values, string $status, int $userId): int
    {
        $problems = [];
        foreach ($this->read($model, $problems) as $entry) {
            $same = array_intersect_key($entry['fields'], $values);
            ksort($same);
            $wanted = $values;
            ksort($wanted);
            if ($same === $wanted) {
                return $entry['id'];
            }
        }

        return $this->entries->create(['model_id' => $model, 'status' => $status, 'fields' => $this->encode($values)], $userId);
    }

    /**
     * Make a draft of each entry that would start being served.
     *
     * @param list<array<string, mixed>> $entries
     * @param list<string>               $problems
     */
    private function draft(int $model, array $entries, int $userId, array &$problems): void
    {
        if ($entries === []) {
            return;
        }

        $this->save($model, ['has_drafts' => 1], $userId, $problems);
        foreach ($entries as $entry) {
            $this->entries->update($entry['id'], ['status' => EntryStatus::DRAFT, 'fields' => $this->encode($entry['fields'])], $userId);
            $problems[] = "Entry {$entry['id']} was attached nowhere and so never shown. It is a draft now. Publish it to make it a page.";
        }
    }

    /**
     * Add the new fields to the page model and take away the old ones.
     *
     * @param list<string> $problems
     */
    private function reshape(int $pageModel, int $partModel, int $userId, array &$problems): void
    {
        $blueprint = (new Blueprints($this->models, $this->modules))->find('PagingSystem', 'page');
        $fields    = array_values(array_filter($this->fieldsOf($pageModel), static fn (array $field): bool => ! in_array($field['id'] ?? null, self::REMOVED, true)));
        $has       = array_column($fields, 'id');
        $new       = array_values(array_filter($blueprint->definitions(['part' => $partModel]), static fn (array $field): bool => in_array($field['id'], self::ADDED, true) && ! in_array($field['id'], $has, true)));

        // The new fields go after the address, where the form of a new page model has them.
        $after = array_search('hyper_page_url', $has, true);
        array_splice($fields, $after === false ? count($fields) : $after + 1, 0, $new);

        $row   = $this->models->findArray($pageModel);
        $label = in_array($row['label_field'] ?? null, self::REMOVED, true) ? ['label_field' => null] : [];

        $this->save($pageModel, ['fields' => $this->encode($fields)] + $label, $userId, $problems);
    }

    /**
     * Save a new version of a model with these changes.
     *
     * @param array<string, mixed> $changes
     * @param list<string>         $problems
     */
    private function save(int $id, array $changes, int $userId, array &$problems): void
    {
        $row = $this->models->findArray($id);

        try {
            $this->models->update($id, $changes + [
                'name'        => (string) $row['name'],
                'group'       => $row['group'] ?? null,
                'icon'        => $row['icon'] ?? null,
                'user_groups' => $row['user_groups'] ?? null,
                'label_field' => $row['label_field'] ?? null,
                'fields'      => (string) $row['fields'],
            ], $userId);
        } catch (IndexingFailed $e) {
            // The model is saved. Indexing starts when the tick can.
            $problems[] = "Model $id was saved but indexing could not start yet: " . $e->getMessage();
        }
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

    /**
     * The first published page at the address that `/` shows when no home page is chosen.
     *
     * @param list<array{id: int, published: bool, fields: array<string, mixed>}> $entries
     */
    private function homeAmong(array $entries): ?int
    {
        $path = config(PagingConfig::class)->homePath;
        foreach ($entries as $entry) {
            if ($entry['published'] && ($entry['fields'][PageParts::FIELD] ?? null) === 'frontend:main' && ($entry['fields']['hyper_page_url'] ?? null) === $path) {
                return $entry['id'];
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fieldsOf(int $model): array
    {
        $row    = $this->models->findArray($model);
        $fields = is_array($row) ? json_decode((string) $row['fields'], true) : null;

        return is_array($fields) ? array_values($fields) : [];
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
