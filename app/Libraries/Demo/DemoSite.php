<?php

namespace App\Libraries\Demo;

use App\Data\Abilities;
use App\Data\EntryStore;
use App\Data\Files;
use App\Data\ModelStore;
use App\Data\WriteVersions;
use App\Modules\Blueprints;
use App\Modules\Modules;
use InvalidArgumentException;
use PagingSystem\Libraries\SiteSettings;
use RuntimeException;

/**
 * Fills a site with a demo of HyperCMS made with the Pages module. It writes through the same classes the admin uses, so the
 * models, the entries and the stored file are what a person would have made by hand.
 *
 * The pages sit in `Content/`. Each file returns a title, an address and the HTML of the page, and the stylesheet that every page
 * loads is stored in the media library and listed in the settings of the site. A page and a part are also given project data, which is what
 * the visual editor opens, so that the editor shows them and not a blank canvas.
 *
 * A seed refuses a site whose page model holds entries. A refresh writes the same content over a site that was seeded before, by
 * finding each entry again from its address or its name, so a changed design reaches the site
 * without a second copy of anything.
 */
final class DemoSite
{
    private const MODULE = 'PagingSystem';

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
     * @throws InvalidArgumentException When the Pages module is not active.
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
        // A page points at the part model, so that one is there first.
        $part  = $this->modelFor('part');
        $page  = $this->modelFor('page');
        $notes = $this->moduleModel();

        $this->say("Models: pages #{$page}, parts #{$part}, module notes #{$notes}.");

        $style = $this->writeStyle();
        [$header, $footer] = $this->writeParts($part);
        $this->writeNotes($notes);
        $home = $this->writePages($page, $notes);
        $this->writeSettings($home, $header, $footer, $style);

        return $this->said;
    }

    /**
     * The model for a blueprint of the Pages module.
     */
    private function modelFor(string $key): int
    {
        $blueprints = new Blueprints($this->models, $this->modules);

        return $blueprints->ensure(self::MODULE, $blueprints->find(self::MODULE, $key), $this->userId);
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
     * The stylesheet is a file of the media library, and the settings of the site list its address. When an earlier seed stored
     * the file and it still exists, it is written over, so every link to it keeps working.
     *
     * @return string The address of the stylesheet.
     */
    private function writeStyle(): string
    {
        $source  = __DIR__ . '/Content/site.css';
        $earlier = db_connect()->table('hyper_files')->like('name', 'hypercms-site', 'after')->orderBy('id', 'DESC')->get(1)->getRowArray();
        $file    = $earlier !== null ? $this->files->find((int) $earlier['id']) : null;
        $target  = $file !== null ? $this->files->absolute($file) : null;

        if ($file !== null && $target !== null && copy($source, $target)) {
            db_connect()->table('hyper_files')->where('id', (int) $file['id'])->update(['size' => (int) filesize($target)]);
            $this->say('Stylesheet written over ' . $file['name'] . '.');

            return '/' . Files::path($file);
        }

        $file = $this->files->store($source, 'hypercms-site.css', '', $this->userId, false);
        $this->say('Stylesheet stored in the media library as ' . $file['name'] . '.');

        return '/' . Files::path($file);
    }

    /**
     * @return array{0: int, 1: int} The entries of the header and the footer.
     */
    private function writeParts(int $model): array
    {
        $parts = require __DIR__ . '/Content/parts.php';
        $ids   = [];
        foreach (['header' => 'Site header', 'footer' => 'Site footer'] as $kind => $title) {
            $ids[] = $this->put($model, 'hyper_title', $title, ['part_kind' => $kind] + $this->editorFields($title, $parts[$kind]));
        }
        $this->say('Header and footer.');

        return $ids;
    }

    /**
     * Make the demo header and footer the defaults of the site, and say which page is the home page and what every page
     * carries. A setting the demo says nothing about is left as it is.
     */
    private function writeSettings(int $home, int $header, int $footer, string $style): void
    {
        $demo   = (require __DIR__ . '/Content/parts.php')['settings'];
        $site   = SiteSettings::read(service('settings'));
        $named  = array_column($demo['meta'], 'name');
        $others = array_filter($site->meta, static fn (array $tag): bool => ! in_array($tag['name'], $named, true));

        // The stylesheet is listed once, whatever number of times the demo is written.
        $sheet  = ['type' => 'style', 'url' => $style, 'placement' => 'head'];
        $assets = [...array_filter($site->assets, static fn (array $asset): bool => $asset !== $sheet), $sheet];

        SiteSettings::from([
            'homePage'      => $home,
            'defaultHeader' => $header,
            'defaultFooter' => $footer,
            'description'   => $demo['description'],
            'meta'          => [...$others, ...$demo['meta']],
            'assets'        => $assets,
        ] + get_object_vars($site))->save(service('settings'));

        // Pages are kept in the cache under the number of the last save.
        (new WriteVersions())->bumpGlobal();
        $this->say('Settings of the site.');
    }

    private function writeNotes(int $notes): void
    {
        foreach ($this->notes() as $item) {
            // A note whose module was renamed is found by the name it had.
            $former = $item['formerly'] ?? null;
            $key    = $former !== null && $this->find($notes, 'name', $former) !== null ? $former : $item['name'];
            $this->put($notes, 'name', $key, ['name' => $item['name'], 'summary' => $item['summary']]);
        }
        $this->say(count($this->notes()) . ' module notes.');
    }

    /**
     * @return int The entry of the home page.
     */
    private function writePages(int $page, int $notes): int
    {
        $ids = [];
        foreach (self::PAGES as $name) {
            $content = require __DIR__ . '/Content/' . $name . '.php';
            if ($content instanceof \Closure) {
                $content = $content($notes);
            }
            $ids[$name] = $this->put($page, 'hyper_page_url', $content['url'], ['hyper_page_url' => $content['url']] + $this->editorFields($content['title'], $content['html']));
            $this->say('Page /' . $content['url'] . '.');
        }

        return $ids['home'];
    }

    /**
     * The title of a page or a part and what the editor owns of it. The project data holds the HTML as the editor reads
     * it, which is the shape the editor starts with, and the editor writes the component list itself on the first save.
     *
     * @return array<string, string>
     */
    private function editorFields(string $title, string $html): array
    {
        return [
            'hyper_title'             => $title,
            'hyper_html'              => $html,
            'hyper_css'               => '',
            'hyper_page_project_data' => json_encode(['pages' => [['component' => $html]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    /**
     * @return list<array{name: string, summary: string}>
     */
    private function notes(): array
    {
        return require __DIR__ . '/Content/module-notes.php';
    }

    /**
     * The entry of a model whose field holds a value, or null.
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
     * such as the parts a page chose, are kept.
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
