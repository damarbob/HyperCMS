<?php

namespace App\Libraries\Demo;

use App\Data\Abilities;
use App\Data\EntryStore;
use App\Data\Files;
use App\Data\ModelStore;
use App\Modules\Blueprints;
use App\Modules\Modules;
use InvalidArgumentException;
use RuntimeException;

/**
 * Fills a site with a demo of HyperCMS made with the Paging System. It writes through the same classes the admin uses, so the
 * models, the entries and the stored file are what a person would have made by hand.
 *
 * The pages sit in `Content/`. Each file returns a title, an address and the HTML of the page, and the stylesheet that every page
 * loads is stored in the media library and listed in the asset model. A page is also given project data, which is what the visual
 * editor opens, so that the editor shows the page and not a blank canvas.
 *
 * A seed refuses a site whose page model holds entries. A refresh writes the same content over a site that was seeded before, by
 * finding each entry again from its address, its attachment or its name, so a changed design reaches the site
 * without a second copy of anything.
 */
final class DemoSite
{
    private const MODULE = 'PagingSystem';

    private const STYLE_LABEL = 'HyperCMS demo stylesheet';

    /**
     * The pages in the order of the menu.
     */
    private const PAGES = ['home', 'features', 'how-it-works', 'modules', 'get-started', 'about'];

    /**
     * @var list<string>
     */
    private array $said = [];

    public function __construct(
        private readonly Modules $modules,
        private readonly ModelStore $models,
        private readonly EntryStore $entries,
        private readonly Files $files,
        private readonly int $userId,
    ) {
    }

    /**
     * The number of entries in the page model that the site would use, or 0 when there is no usable page model yet.
     */
    public function existingPages(): int
    {
        $blueprints = new Blueprints($this->models, $this->modules);
        $fitting    = array_column($blueprints->fitting(self::MODULE, $blueprints->find(self::MODULE, 'page')), 'id');
        $current    = $this->modules->modelOf(self::MODULE, 'page');
        $model      = $current !== null && in_array($current, $fitting, true) ? $current : ($fitting[0] ?? null);

        return $model === null ? 0 : (int) $this->entries->countForModel($model);
    }

    /**
     * @return list<string> What was made, one line each.
     *
     * @throws InvalidArgumentException When the Paging System is not active.
     * @throws RuntimeException         When the page model already holds entries.
     */
    public function seed(): array
    {
        if ($this->existingPages() > 0) {
            throw new RuntimeException('The page model already holds entries, so the demo would sit beside them. Use a database with no pages, or refresh the demo that is there.');
        }

        return $this->write();
    }

    /**
     * Write the demo over the entries that an earlier seed made, and make whatever is missing.
     *
     * @return list<string>
     */
    public function refresh(): array
    {
        return $this->write();
    }

    /**
     * @return list<string>
     */
    private function write(): array
    {
        $page    = $this->modelFor('page');
        $asset   = $this->modelFor('asset');
        $meta    = $this->modelFor('meta');
        $notes   = $this->moduleModel();

        $this->say("Models: pages #{$page}, assets #{$asset}, meta tags #{$meta}, module notes #{$notes}.");

        $this->writeStyle($asset);
        $this->writeMeta($meta);
        $this->writeParts($page);
        $this->writeNotes($notes);
        $this->writePages($page, $notes);

        return $this->said;
    }

    /**
     * The model for a blueprint of the Paging System. The one already chosen is kept, a model that fits is chosen next, and one
     * is made only when none fits.
     */
    private function modelFor(string $key): int
    {
        $blueprints = new Blueprints($this->models, $this->modules);
        $blueprint  = $blueprints->find(self::MODULE, $key);
        $fitting    = array_column($blueprints->fitting(self::MODULE, $blueprint), 'id');
        $current    = $this->modules->modelOf(self::MODULE, $key);

        if ($current !== null && in_array($current, $fitting, true)) {
            return $current;
        }
        if ($fitting !== []) {
            $this->modules->useModel(self::MODULE, $key, $fitting[0]);

            return $fitting[0];
        }

        return $blueprints->make(self::MODULE, $blueprint, $this->userId);
    }

    /**
     * The model of the module notes. It is not a blueprint of the module, so an earlier one is found by its name and fields.
     */
    private function moduleModel(): int
    {
        foreach ($this->models->allArray() as $model) {
            $fields = json_decode((string) ($model['fields'] ?? ''), true);
            $ids    = is_array($fields) ? array_column($fields, 'id') : [];
            if ($model['name'] === 'Module' && in_array('name', $ids, true) && in_array('summary', $ids, true)) {
                return (int) $model['id'];
            }
        }

        $fields = [
            ['id' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'filterable' => true, 'help' => 'The name of the module, such as Media.'],
            ['id' => 'summary', 'label' => 'Summary', 'type' => 'longtext', 'list' => false, 'help' => 'One short sentence on what the module does. The modules page puts it in a meta tag.'],
        ];

        return $this->models->create([
            'name'        => 'Module',
            'group'       => 'Site',
            'icon'        => 'doc',
            'fields'      => json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'label_field' => 'name',
            'access'      => ['developer' => Abilities::MODEL_ACTIONS],
        ], $this->userId);
    }

    /**
     * The stylesheet is a file of the media library. When the asset entry of an earlier seed names a file that still exists, the
     * file is written over, so every link to it keeps working.
     */
    private function writeStyle(int $asset): void
    {
        $source  = __DIR__ . '/Content/site.css';
        $earlier = $this->find($asset, 'asset_label', self::STYLE_LABEL);
        $file    = $earlier !== null && is_int($earlier['fields']['asset_url'] ?? null) ? $this->files->find($earlier['fields']['asset_url']) : null;
        $target  = $file !== null ? $this->files->absolute($file) : null;

        if ($file !== null && $target !== null && copy($source, $target)) {
            db_connect()->table('hyper_files')->where('id', (int) $file['id'])->update(['size' => (int) filesize($target)]);
            $this->say('Stylesheet written over ' . $file['name'] . '.');

            return;
        }

        $file = $this->files->store($source, 'hypercms-site.css', '', $this->userId, false);
        $this->put($asset, 'asset_label', self::STYLE_LABEL, [
            'asset_label'     => self::STYLE_LABEL,
            'asset_url'       => (int) $file['id'],
            'asset_type'      => 'style',
            'asset_placement' => 'head',
        ]);
        $this->say('Stylesheet stored in the media library as ' . $file['name'] . ' and listed as an asset.');
    }

    private function writeMeta(int $meta): void
    {
        $parts = require __DIR__ . '/Content/parts.php';
        foreach ($parts['meta'] as [$name, $content]) {
            $this->put($meta, 'meta_name', $name, ['meta_name' => $name, 'meta_content' => $content]);
        }
        $this->say(count($parts['meta']) . ' meta tags.');
    }

    private function writeParts(int $page): void
    {
        $parts = require __DIR__ . '/Content/parts.php';
        foreach (['header' => ['Site header', 'frontend:header'], 'footer' => ['Site footer', 'frontend:footer']] as $key => [$title, $hook]) {
            $this->put($page, 'hyper_page_hook_id', $hook, $this->pageFields($title, $hook, '', $parts[$key]));
        }
        $this->say('Header and footer.');
    }

    private function writeNotes(int $notes): void
    {
        foreach ($this->notes() as $item) {
            $this->put($notes, 'name', $item['name'], ['name' => $item['name'], 'summary' => $item['summary']]);
        }
        $this->say(count($this->notes()) . ' module notes.');
    }

    private function writePages(int $page, int $notes): void
    {
        foreach (self::PAGES as $name) {
            $content = require __DIR__ . '/Content/' . $name . '.php';
            if ($content instanceof \Closure) {
                $content = $content($notes);
            }
            $this->put($page, 'hyper_page_url', $content['url'], $this->pageFields($content['title'], 'frontend:main', $content['url'], $content['html']));
            $this->say('Page /' . $content['url'] . '.');
        }
    }

    /**
     * The fields of an entry of the page model. The project data holds the page as the editor reads it, which is the shape the
     * editor starts a new page with, and the editor writes the component list itself when the page is first saved.
     *
     * @return array<string, mixed>
     */
    private function pageFields(string $title, string $hook, string $url, string $html): array
    {
        $fields = [
            'hyper_title'             => $title,
            'hyper_page_hook_id'      => $hook,
            'hyper_html'              => $html,
            'hyper_css'               => '',
            'hyper_page_project_data' => json_encode(['pages' => [['component' => $html]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        if ($url !== '') {
            $fields['hyper_page_url'] = $url;
        }

        return $fields;
    }

    /**
     * @return list<array{name: string, summary: string}>
     */
    private function notes(): array
    {
        return require __DIR__ . '/Content/module-notes.php';
    }

    /**
     * The entry of a model whose field holds a value, or null. A header and a footer are found by their attachment, which a
     * page of the site never shares, and a page by its address.
     *
     * @return array{id: int, fields: array<string, mixed>}|null
     */
    private function find(int $model, string $field, string $value): ?array
    {
        foreach ($this->entries->ofModels([$model]) as $row) {
            if ((int) ($row['model_id'] ?? 0) !== $model) {
                continue;
            }
            $fields = json_decode((string) ($row['fields'] ?? ''), true);
            if (is_array($fields) && ! array_is_list($fields) && ($fields[$field] ?? null) === $value) {
                return ['id' => (int) $row['id'], 'fields' => $fields];
            }
        }

        return null;
    }

    /**
     * Write an entry, over the one an earlier run made when there is one. The values the earlier entry holds for other fields,
     * such as the component list the editor saved, are kept.
     *
     * @param array<string, mixed> $fields
     */
    private function put(int $model, string $key, string $value, array $fields): int
    {
        $earlier = $this->find($model, $key, $value);
        if ($earlier === null) {
            return $this->entries->create(['model_id' => $model, 'fields' => json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], $this->userId);
        }

        $this->entries->update($earlier['id'], ['fields' => json_encode($fields + $earlier['fields'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], $this->userId);

        return $earlier['id'];
    }

    private function say(string $line): void
    {
        $this->said[] = $line;
    }
}
