<?php

namespace PagingSystem\Controllers;

use App\Data\Entries\SecretFields;
use App\Modules\ModuleController;
use CodeIgniter\Exceptions\PageNotFoundException;
use PagingSystem\Libraries\HtmlSanitizer;
use PagingSystem\Libraries\Pages;
use PagingSystem\Libraries\SiteSettings;

/**
 * The visual editor of a page, or of a header or footer. It opens one entry of the page model or the part model, and saving
 * writes the three fields that the editor owns, the HTML, the CSS and the project data, and leaves every other field of the
 * entry alone. The person must be allowed to open the pages and to change entries of that model. Code in the HTML is kept only
 * for a person who has the ability to use unfiltered HTML.
 */
class Editor extends ModuleController
{
    /**
     * The editor's own fields, and the largest text each may hold. A page is a document, so the limits are generous.
     */
    private const FIELDS = [
        'html'    => ['hyper_html', 4_000_000],
        'css'     => ['hyper_css', 2_000_000],
        'project' => ['hyper_page_project_data', 8_000_000],
    ];

    protected $helpers = ['hyper_url'];

    public function index()
    {
        $entryId = (int) $this->request->getGet('entry_id');
        if ($entryId < 1) {
            throw PageNotFoundException::forPageNotFound(lang('Admin.noEntryFound'));
        }

        $entry = $this->editable($entryId);
        if ($entry === null) {
            throw PageNotFoundException::forPageNotFound(lang('Admin.noEntryFoundWithIdx', ['x' => $entryId]));
        }

        $values = json_decode((string) $entry['fields'], true);
        $values = is_array($values) && ! array_is_list($values) ? $values : [];

        // The scripts and styles of the site are loaded into the canvas, by the placement they ask for.
        $canvas = ['styles' => ['head' => [], 'body' => []], 'scripts' => ['head' => [], 'body' => []]];
        $assets = $this->pages()->assets();
        foreach ($assets as $asset) {
            $canvas[$asset['type'] === 'script' ? 'scripts' : 'styles'][$asset['placement'] === 'body' ? 'body' : 'head'][] = $asset['url'];
        }

        $model = (int) service('entryStore')->modelIdOf((int) $entry['id']);
        $parts = $this->canvasParts((int) $entry['id'], $model, $values);

        $label  = static fn (string $key): string => lang('PagingSystem.editor_' . $key);
        $labels = [];
        foreach (['back', 'devices', 'desktop', 'tablet', 'mobileLandscape', 'mobilePortrait', 'undo', 'redo', 'save', 'unsaved', 'import', 'importHelp', 'chooseImage', 'files', 'searchBlocks', 'classMode', 'entryValue', 'attributes', 'addAttribute', 'attributeName', 'attributeValue', 'removeAttribute', 'libraryMissing', 'hello', 'saveFailed', 'parts', 'editPart', 'partScripts', 'query_model_id', 'query_find_field', 'query_find_value', 'query_return_field'] as $key) {
            $labels[$key] = $label($key);
        }

        $name  = (string) ($values[Pages::TITLE] ?? '') !== '' ? (string) $values[Pages::TITLE] : lang('PagingSystem.editor_untitled');

        return view('PagingSystem\Views\editor', [
            'title'  => lang('PagingSystem.editor-x', ['x' => $name]),
            'editor' => [
                'entryId'   => (int) $entry['id'],
                'pageTitle' => $name,
                'back'      => base_url('admin/model/' . $model . '/' . (int) $entry['id'] . '/edit'),
                'save'      => base_url('admin/editor/' . (int) $entry['id'] . '/save'),
                'upload'    => base_url('admin/ps/api/assets/upload'),
                'models'    => base_url('admin/ps/api/models'),
                'csrf'      => ['name' => csrf_token(), 'hash' => csrf_hash()],
                'project'   => (string) ($values[Pages::PROJECT] ?? ''),
                'html'      => (string) ($values[Pages::HTML] ?? ''),
                'css'       => (string) ($values[Pages::CSS] ?? ''),
                'canvas'    => $canvas,
                'tui'       => module_assets_url('PagingSystem', 'lib/tui/'),
                'bootstrap' => Pages::usesBootstrap($assets),
                'parts'     => $parts,
                'labels'    => $labels,
            ],
        ]);
    }

    /**
     * The models that the person may read, with their fields, for the pickers of the editor. It is the list that the admin
     * menu shows, and the defaults of password fields are left out, as in the API.
     */
    public function models()
    {
        $user   = auth()->user();
        $hidden = service('permissions')->can($user, 'models.manage') ? [] : service('modelAccess')->hiddenIds($user);
        $rows   = service('modelStore')->dataTable(['draw' => 1, 'length' => -1], $hidden)['data'];

        $data = [];
        foreach ($rows as $row) {
            $data[] = ['id' => $row['id'], 'name' => $row['name'], 'fields' => SecretFields::withoutDefaults((string) $row['fields'])];
        }

        return $this->json(['data' => $data]);
    }

    public function save($id = 0)
    {
        $entry = $this->editable((int) $id);
        if ($entry === null) {
            return $this->json(['error' => lang('PagingSystem.editorNotAllowed')], 403);
        }

        $values = json_decode((string) $entry['fields'], true);
        $values = is_array($values) && ! array_is_list($values) ? $values : [];

        foreach (self::FIELDS as $posted => [$field, $limit]) {
            $text = $this->request->getPost($posted);
            if (! is_string($text) || strlen($text) > $limit) {
                return $this->json(['error' => lang('PagingSystem.saveFailed')], 422);
            }
            // The project data is JSON that the editor reads back, so broken JSON is refused.
            if ($posted === 'project' && $text !== '' && json_decode($text) === null && strtolower(trim($text)) !== 'null') {
                return $this->json(['error' => lang('PagingSystem.saveFailed')], 422);
            }
            $values[$field] = $text;
        }

        $message = 'savedPage';
        if (! $this->allowed('html.unfiltered')) {
            $sanitizer = new HtmlSanitizer();
            $html = $sanitizer->clean($values[Pages::HTML]);
            $css  = $sanitizer->cleanCss($values[Pages::CSS]);
            // What is stored is always the cleaned text. Whether it differs only picks the message.
            if ($sanitizer->changes($values[Pages::HTML]) || $css !== $values[Pages::CSS]) {
                $message = 'savedPageFiltered';
            }
            $values[Pages::HTML] = $html;
            $values[Pages::CSS]  = $css;
            // The project data is read back by the editor of whoever opens the page next, and the person could have posted
            // anything in it. The editor starts from the HTML when there is none.
            $values[Pages::PROJECT] = '';
        }

        try {
            service('entryStore')->update((int) $id, ['fields' => json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], (int) auth()->id());
        } catch (\Throwable $e) {
            log_message('error', 'A page could not be saved from the editor. {message}', ['message' => $e->getMessage()]);

            return $this->json(['error' => lang('PagingSystem.saveFailed')], 500);
        }

        return $this->json(['success' => lang('PagingSystem.' . $message)]);
    }

    /**
     * What the canvas shows around the entry, so the person sees the whole page: the header and the footer, and the head
     * code of the site. A page has its own parts, and a part is shown with the default of the other kind. They come in the
     * order of their ids, which is the order their rules apply in on the site.
     *
     * @param array<string, mixed> $values The values of the entry that is edited.
     *
     * @return list<array<string, mixed>>
     */
    private function canvasParts(int $entryId, int $model, array $values): array
    {
        $site   = SiteSettings::read(service('settings'));
        $isPart = $model === $this->pages()->modelId('part');
        $around = $this->pages()->partsOf($isPart ? [] : $values, $site);
        if ($isPart) {
            unset($around[(string) ($values[Pages::KIND] ?? 'header')]);
        }
        $around = array_filter($around, static fn (?array $part): bool => $part !== null && (int) $part['id'] !== $entryId);
        uasort($around, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        $parts = [];
        foreach ($around as $kind => $part) {
            $html    = (string) ($part['fields'][Pages::HTML] ?? '');
            $title   = trim((string) ($part['fields'][Pages::TITLE] ?? ''));
            $parts[] = [
                'id'      => (int) $part['id'],
                'kind'    => $kind,
                'title'   => $title !== '' ? $title : lang('PagingSystem.editor_untitled'),
                'html'    => $html,
                'css'     => (string) ($part['fields'][Pages::CSS] ?? ''),
                'scripts' => str_contains(strtolower($html), '<script'),
                'edit'    => base_url('admin/editor?entry_id=' . (int) $part['id']),
            ];
        }

        // The head code comes after the parts, which is where a page gets it.
        if ($site->headCode !== '') {
            $parts[] = ['id' => 0, 'kind' => 'head', 'title' => '', 'html' => $site->headCode, 'css' => '', 'scripts' => false, 'edit' => ''];
        }

        return $parts;
    }

    /**
     * The entry, when it is a page or a part and the person may change it. Null otherwise.
     *
     * @return array<string, mixed>|null
     */
    private function editable(int $id): ?array
    {
        $models = array_filter([$this->pages()->modelId('page'), $this->pages()->modelId('part')]);
        $entry  = $id > 0 ? service('entryStore')->findArray($id) : false;
        $model  = is_array($entry) ? (int) service('entryStore')->modelIdOf($id) : 0;
        if (! in_array($model, $models, true)) {
            return null;
        }

        return $this->allowed('entries.update', $model) ? $entry : null;
    }

    private function pages(): Pages
    {
        return new Pages(service('modules'), service('entryStore'), new \App\Data\WriteVersions());
    }
}
