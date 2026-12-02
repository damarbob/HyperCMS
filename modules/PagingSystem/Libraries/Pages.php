<?php

namespace PagingSystem\Libraries;

use App\Data\Entries\EntryStatus;
use App\Data\Entries\FieldFilters;
use App\Data\Entries\ScanLimitExceeded;
use App\Data\Entries\SecretFields;
use App\Data\EntryStore;
use App\Data\WriteVersions;
use App\Modules\Modules;
use StarDust\Filter\Ast\AndNode;
use StarDust\Read\SortDirection;
use StarDust\Read\SortSpec;

/**
 * Reads the pages, the parts and the assets that the page module serves.
 *
 * The models are the ones chosen in the settings of the module, and nothing here looks through the models to find them. A
 * page is found by its address through one indexed read of the `hyper_page_url` field. While a field is still being
 * indexed, which the tick finishes after a model is changed, the same question is answered by reading the entries of the
 * model instead. A part is read by its id, which a page or the settings of the site name.
 *
 * A page, a part or an asset that is a draft is not served. A model keeps drafts only when it opts in, and every entry of
 * a model that does not is published.
 */
class Pages
{
    public const URL         = 'hyper_page_url';
    public const TITLE       = 'hyper_title';
    public const HTML        = 'hyper_html';
    public const CSS         = 'hyper_css';
    public const PROJECT     = 'hyper_page_project_data';
    public const DESCRIPTION = 'page_description';
    public const HEADER      = 'page_header';
    public const FOOTER      = 'page_footer';
    public const KIND        = 'part_kind';

    /**
     * The two places a part has around a page, which are also the two kinds of part.
     */
    public const SLOTS = ['header' => self::HEADER, 'footer' => self::FOOTER];

    /**
     * The most entries one indexed read, or one list to choose from, brings.
     */
    private const LIMIT = 200;

    public function __construct(private readonly Modules $modules, private readonly EntryStore $entries, private readonly WriteVersions $versions)
    {
    }

    /**
     * The model chosen for `page`, `part` or `asset`, or null when none is chosen.
     */
    public function modelId(string $key): ?int
    {
        return $this->modules->modelOf('PagingSystem', $key);
    }

    /**
     * A number that changes whenever anything is saved, so a page kept under it is never older than the data.
     */
    public function version(): int
    {
        return $this->versions->global();
    }

    /**
     * The pages of the site that were edited last, newest first.
     *
     * @return list<array{id: int, title: string, path: string, edited: string}>
     */
    public function latest(int $limit): array
    {
        $pages = [];
        foreach ($this->newest('page', $limit) as $row) {
            $page    = $this->present($row);
            $title   = trim((string) ($page['fields'][self::TITLE] ?? ''));
            $pages[] = [
                'id'     => $page['id'],
                'title'  => $title !== '' ? $title : '#' . $page['id'],
                'path'   => trim((string) ($page['fields'][self::URL] ?? '')),
                'edited' => (string) ($row['date_modified'] ?? ''),
            ];
        }

        return $pages;
    }

    /**
     * The page whose address is the path, or null.
     *
     * @return array{id: int, fields: array<string, mixed>}|null
     */
    public function find(string $path): ?array
    {
        $model = $this->modelId('page');

        return $model === null ? null : ($this->where($model, self::URL, [$path])[0] ?? null);
    }

    /**
     * Whether a page has the address already, a draft one included.
     */
    public function addressTaken(string $path): bool
    {
        $model = $this->modelId('page');
        if ($model === null) {
            return false;
        }

        $indexed = $this->entries->indexedFields($model);
        if (isset($indexed[self::URL])) {
            $filter = FieldFilters::parse([self::URL => ['eq' => $path]], $indexed);

            return $this->entries->fieldPage($model, [], SortSpec::byId(SortDirection::Asc), $filter, 1, 1, 1)['data'] !== [];
        }

        foreach ($this->entries->ofModels([$model]) as $row) {
            if ((int) ($row['model_id'] ?? 0) === $model && ($this->present($row)['fields'][self::URL] ?? null) === $path) {
                return true;
            }
        }

        return false;
    }

    /**
     * The published pages of the site, by title, for a choice among them.
     *
     * @return list<array{id: int, title: string, path: string}>
     */
    public function choices(): array
    {
        $pages = [];
        foreach ($this->titled('page') as [$page, $title]) {
            $pages[] = ['id' => $page['id'], 'title' => $title, 'path' => trim((string) ($page['fields'][self::URL] ?? ''))];
        }

        return $pages;
    }

    /**
     * The published parts of one kind, by name, for a choice among them.
     *
     * @return list<array{id: int, title: string, path: string}>
     */
    public function partChoices(string $kind): array
    {
        $parts = [];
        foreach ($this->titled('part') as [$part, $title]) {
            if (($part['fields'][self::KIND] ?? null) === $kind) {
                $parts[] = ['id' => $part['id'], 'title' => $title, 'path' => ''];
            }
        }

        return $parts;
    }

    /**
     * The page that an entry is, or null when the entry is not a published page of the site.
     *
     * @return array{id: int, fields: array<string, mixed>}|null
     */
    public function page(int $id): ?array
    {
        return $this->entryOf('page', $id);
    }

    /**
     * The part that an entry is, or null when the entry is not a published part.
     *
     * @return array{id: int, fields: array<string, mixed>}|null
     */
    public function part(int $id): ?array
    {
        return $this->entryOf('part', $id);
    }

    /**
     * The header and the footer of a page. A page that chooses none, or one that cannot be served, has the one of the
     * site.
     *
     * @param array<string, mixed> $fields The values of the page.
     *
     * @return array{header: array{id: int, fields: array<string, mixed>}|null, footer: array{id: int, fields: array<string, mixed>}|null}
     */
    public function partsOf(array $fields, SiteSettings $site): array
    {
        $parts = [];
        foreach (self::SLOTS as $slot => $field) {
            $own          = is_numeric($fields[$field] ?? null) ? $this->part((int) $fields[$field]) : null;
            $default      = $slot === 'header' ? $site->defaultHeader : $site->defaultFooter;
            $parts[$slot] = $own ?? ($default === null ? null : $this->part($default));
        }

        return $parts;
    }

    /**
     * The page that `/` shows, which is the chosen one while it can be served and else the page at the usual address.
     *
     * @return array{id: int, fields: array<string, mixed>}|null
     */
    public function home(?int $chosen, string $path): ?array
    {
        return ($chosen === null ? null : $this->page($chosen)) ?? $this->find($path);
    }

    /**
     * The scripts and styles that every page loads.
     *
     * @return list<array{type: string, url: string, placement: string}>
     */
    public function assets(): array
    {
        $found = [];
        foreach ($this->all('asset') as $asset) {
            $type = (string) ($asset['fields']['asset_type'] ?? '');
            $url  = $this->urlOf($asset['fields']['asset_url'] ?? null);
            if ($url === '' || ! in_array($type, ['script', 'style'], true)) {
                continue;
            }
            $found[] = ['type' => $type, 'url' => $url, 'placement' => (string) ($asset['fields']['asset_placement'] ?? 'head')];
        }

        return $found;
    }

    /**
     * Whether one of the style assets is Bootstrap, by the name of its file, such as `bootstrap.min.css`. The Bootstrap blocks
     * of the editor are only worth offering then, because a block dropped on a site without Bootstrap has no styling.
     *
     * @param list<array{type: string, url: string, placement: string}> $assets
     */
    public static function usesBootstrap(array $assets): bool
    {
        foreach ($assets as $asset) {
            $file = basename((string) parse_url($asset['url'], PHP_URL_PATH));
            if ($asset['type'] === 'style' && preg_match('/^bootstrap([.\-_].*)?\.css$/i', $file) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first value of a field among the entries of a model whose field equals a value. The dynamic meta tags of a page use
     * it, and the page names the model, the field to look in, the value and the field to take.
     */
    public function lookup(int $modelId, string $findField, string $findValue, string $returnField): ?string
    {
        // The page names the model, and the visitor gives the value to find. A password field is neither searched nor read, since
        // its value would otherwise leak into a tag that anyone can load.
        $secret = $this->secretFields($modelId);
        if (in_array($findField, $secret, true) || in_array($returnField, $secret, true)) {
            return null;
        }

        foreach ($this->where($modelId, $findField, [$findValue], 1) as $entry) {
            if (isset($entry['fields'][$returnField]) && is_scalar($entry['fields'][$returnField])) {
                return (string) $entry['fields'][$returnField];
            }
        }

        return null;
    }

    /**
     * The ids of the password fields of a model, the ones it has and the ones it had in an earlier saved version.
     *
     * @return list<string>
     */
    protected function secretFields(int $modelId): array
    {
        $model = service('modelStore')->findArray($modelId);

        return array_values(array_unique([
            ...SecretFields::ids(is_array($model) ? (string) ($model['fields'] ?? '') : ''),
            ...(SecretFields::pastIds([$modelId])[$modelId] ?? []),
        ]));
    }

    /**
     * The published entry of the model chosen for a key that has an id, or null.
     *
     * @return array{id: int, fields: array<string, mixed>}|null
     */
    private function entryOf(string $key, int $id): ?array
    {
        $model = $this->modelId($key);
        $row   = $model === null ? false : $this->entries->findArray($id);
        if ($row === false || (int) ($row['model_id'] ?? 0) !== $model || ! $this->published($row)) {
            return null;
        }

        return $this->present($row);
    }

    /**
     * The rows of the model chosen for a key that were edited last, drafts included.
     *
     * @return list<array<string, mixed>>
     */
    private function newest(string $key, int $limit): array
    {
        $model = $this->modelId($key);
        if ($model === null) {
            return [];
        }

        return $this->entries->dataTable([
            'draw'     => 1,
            'start'    => 0,
            'length'   => $limit,
            'model_id' => $model,
            'order'    => [['column' => 0, 'dir' => 'desc']],
            'columns'  => [['data' => 'date_modified']],
        ])['data'];
    }

    /**
     * The published entries of the model chosen for a key, each with its title, by title.
     *
     * @return list<array{0: array{id: int, fields: array<string, mixed>}, 1: string}>
     */
    private function titled(string $key): array
    {
        $found = [];
        foreach ($this->newest($key, self::LIMIT) as $row) {
            if (! $this->published($row)) {
                continue;
            }
            $entry   = $this->present($row);
            $title   = trim((string) ($entry['fields'][self::TITLE] ?? ''));
            $found[] = [$entry, $title !== '' ? $title : '#' . $entry['id']];
        }
        usort($found, static fn (array $a, array $b): int => strcasecmp($a[1], $b[1]) ?: $a[0]['id'] <=> $b[0]['id']);

        return $found;
    }

    /**
     * Every entry of the model chosen for a key.
     *
     * @return list<array{id: int, fields: array<string, mixed>}>
     */
    private function all(string $key): array
    {
        $model = $this->modelId($key);
        if ($model === null) {
            return [];
        }

        $rows = [];
        foreach ($this->entries->ofModels([$model]) as $row) {
            if ((int) ($row['model_id'] ?? 0) === $model && $this->published($row)) {
                $rows[] = $this->present($row);
            }
        }
        usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return $rows;
    }

    /**
     * The entries of a model whose field holds one of the values. The index answers when the field is indexed, and the
     * entries are read otherwise.
     *
     * @param list<string> $values
     *
     * @return list<array{id: int, fields: array<string, mixed>}>
     */
    protected function where(int $modelId, string $field, array $values, int $limit = self::LIMIT): array
    {
        $indexed = $this->entries->indexedFields($modelId);
        if (isset($indexed[$field])) {
            $filter = FieldFilters::parse([$field => count($values) === 1 ? ['eq' => $values[0]] : ['in' => $values]], $indexed);
            // A draft is left out by the index when the model keeps them, so one cannot take the place of the published page that
            // shares its address. The status of each row is checked below as well.
            if (isset($indexed[EntryStatus::FIELD])) {
                $filter = new AndNode([...($filter instanceof AndNode ? $filter->args : [$filter]), FieldFilters::parse([EntryStatus::FIELD => EntryStatus::PUBLISHED], $indexed)]);
            }
            $page = $this->entries->fieldPage($modelId, [], SortSpec::byId(SortDirection::Asc), $filter, $limit, 1, 1);

            return array_map($this->present(...), array_values(array_filter($page['data'], $this->published(...))));
        }

        try {
            $rows = $this->entries->ofModels([$modelId]);
        } catch (ScanLimitExceeded) {
            return [];
        }

        $found = [];
        foreach ($rows as $row) {
            if ((int) ($row['model_id'] ?? 0) !== $modelId || ! $this->published($row)) {
                continue;
            }
            $entry = $this->present($row);
            if (in_array($entry['fields'][$field] ?? null, $values, true)) {
                $found[] = $entry;
            }
            if (count($found) >= $limit) {
                break;
            }
        }

        return $found;
    }

    /**
     * Whether an entry row is published, which every entry of a model that keeps no drafts is.
     *
     * @param array<string, mixed> $row
     */
    private function published(array $row): bool
    {
        return ($row['status'] ?? EntryStatus::PUBLISHED) === EntryStatus::PUBLISHED;
    }

    /**
     * An entry row as its id and its values.
     *
     * @param array<string, mixed> $row
     *
     * @return array{id: int, fields: array<string, mixed>}
     */
    private function present(array $row): array
    {
        $fields = json_decode((string) ($row['fields'] ?? ''), true);

        return ['id' => (int) $row['id'], 'fields' => is_array($fields) && ! array_is_list($fields) ? $fields : []];
    }

    /**
     * The address of an asset, which is the id of a library file or a link.
     */
    private function urlOf(mixed $value): string
    {
        if (is_int($value)) {
            $file = service('files')->find($value);

            return $file === null ? '' : '/' . \App\Data\Files::path($file);
        }

        return is_string($value) ? trim($value) : '';
    }
}
