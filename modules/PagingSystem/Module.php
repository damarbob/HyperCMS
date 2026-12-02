<?php

namespace PagingSystem;

use App\Modules\Blueprint;
use App\Modules\Module as BaseModule;
use App\Modules\ModuleRoutes;
use App\Modules\SettingsScreen;
use App\Modules\Slots;
use App\Data\WriteVersions;
use App\Modules\Slots\DashboardPanels;
use App\Modules\Slots\EntryBeforeSave;
use App\Modules\Slots\EntryFormFields;
use App\Modules\Slots\EntryFormToolbar;
use App\Modules\Slots\ModelListNew;
use PagingSystem\Config\PagingSystem as PagingConfig;
use PagingSystem\Libraries\HtmlSanitizer;
use PagingSystem\Libraries\Pages;

/**
 * Pages of the site, made in a visual editor. It uses the abilities `pages.manage` and `html.unfiltered` of core, and three models that the
 * settings of the module name: the page model, the model of the headers and footers, and the model of the scripts and
 * styles every page loads. Every address that no other route takes goes to the page that has it.
 */
final class Module extends BaseModule
{
    public function title(): string
    {
        return lang('PagingSystem.moduleName');
    }

    public function settings(): array
    {
        return [new SettingsScreen('paging-system', lang('PagingSystem.moduleName'), base_url('admin/settings/paging-system'), 'pages.manage')];
    }

    public function routes(ModuleRoutes $routes): void
    {
        $routes->admin('pages.manage', static function ($routes): void {
            $routes->get('pages/new', 'NewPage::index');
            $routes->post('pages/new', 'NewPage::create');
            $routes->get('editor', 'Editor::index');
            $routes->post('editor/(:num)/save', 'Editor::save/$1');
            $routes->post('ps/api/models', 'Editor::models');
            $routes->get('settings/paging-system', 'Settings::index');
            $routes->post('settings/paging-system', 'Settings::update');
            $routes->post('settings/paging-system/site', 'Settings::site');
            $routes->post('settings/paging-system/make/(:segment)', 'Settings::make/$1');
        });

        $routes->admin('media.manage', static function ($routes): void {
            $routes->post('ps/api/assets/upload', 'Assets::assetsUpload');
        });

        // Last, so that the routes of the modules above are tried first. The pattern leaves out the addresses of the
        // application, which the configuration lists.
        $routes->site(static function ($routes): void {
            $routes->get('/', 'Frontend::index');
            $routes->get(config(PagingConfig::class)->routePattern(), 'Frontend::index');
        });
    }

    public function slots(Slots $slots): void
    {
        $slots->on(Slots::ENTRY_FORM_TOOLBAR, static function (EntryFormToolbar $toolbar): void {
            $modules = service('modules');
            $edited  = [$modules->modelOf('PagingSystem', 'page'), $modules->modelOf('PagingSystem', 'part')];
            if (in_array($toolbar->modelId, $edited, true) && ! $toolbar->isNew() && can('pages.manage')) {
                $toolbar->link(lang('PagingSystem.openWithEditor'), base_url('admin/editor?entry_id=' . $toolbar->entryId), 'edit');
            }
        });

        // The editor fills these in, so the form would only offer to break them.
        $slots->on(Slots::ENTRY_FORM_FIELDS, static function (EntryFormFields $fields): void {
            $modules = service('modules');
            if (in_array($fields->modelId, [$modules->modelOf('PagingSystem', 'page'), $modules->modelOf('PagingSystem', 'part')], true)) {
                $fields->hide(Pages::HTML, Pages::CSS, Pages::PROJECT);
            }
        });

        // Code in a page runs on the address of the admin, so it is kept for people who may use unfiltered HTML. This is the one
        // place every save passes, whether it comes from the form, a restored version, the API or an import. A save with no
        // signed-in person, such as the command line or the tick, is trusted.
        $slots->on(Slots::ENTRY_BEFORE_SAVE, static function (EntryBeforeSave $save): void {
            $modules = service('modules');
            if (! in_array($save->modelId, [$modules->modelOf('PagingSystem', 'page'), $modules->modelOf('PagingSystem', 'part')], true) || ! auth()->loggedIn()) {
                return;
            }
            try {
                if (can('html.unfiltered')) {
                    return;
                }
            } catch (\InvalidArgumentException) {
                // Without the ability registered, nobody may use it.
            }

            $sanitizer = new HtmlSanitizer();
            $html      = $save->get(Pages::HTML);
            $css       = $save->get(Pages::CSS);
            $cleanHtml = is_string($html) ? $sanitizer->clean($html) : $html;
            $cleanCss  = is_string($css) ? $sanitizer->cleanCss($css) : $css;
            $save->set(Pages::HTML, $cleanHtml);
            $save->set(Pages::CSS, $cleanCss);

            // Project data that no longer matches the cleaned code would bring the code back in the editor.
            if ($cleanHtml !== $html || $cleanCss !== $css) {
                $save->set(Pages::PROJECT, '');
            }
        });

        $slots->on(Slots::MODEL_LIST_NEW, static function (ModelListNew $new): void {
            if ($new->modelId === service('modules')->modelOf('PagingSystem', 'page') && can('pages.manage')) {
                $new->pointTo(base_url('admin/pages/new'));
            }
        });

        $slots->on(Slots::DASHBOARD_PANELS, static function (DashboardPanels $panels): void {
            $page = service('modules')->modelOf('PagingSystem', 'page');
            if ($page === null || ! can('entries.read', $page)) {
                return;
            }

            $latest = (new Pages(service('modules'), service('entryStore'), new WriteVersions()))->latest(5);
            $panels->panel(lang('PagingSystem.dashboardPages'), 'PagingSystem\Views\dashboard_pages', ['pages' => $latest], 'pages.manage', DashboardPanels::SIDE, base_url('admin/model/' . $page), lang('PagingSystem.dashboardAllPages'));
        });
    }

    public function blueprints(): array
    {
        $code = static fn (string $id, string $label, string $language, string $help): array => ['id' => $id, 'label' => $label, 'type' => 'code', 'language' => $language, 'list' => false, 'help' => $help];
        $part = static fn (string $id, string $label, string $help): array => ['id' => $id, 'label' => $label, 'type' => 'relation', 'help' => $help];

        return [
            new Blueprint(
                'page',
                lang('PagingSystem.page'),
                lang('PagingSystem.pageModelText'),
                [
                    ['id' => 'hyper_title', 'label' => 'Title', 'type' => 'text', 'required' => true, 'help' => 'The title of the page.'],
                    ['id' => 'hyper_page_url', 'label' => 'Address', 'type' => 'text', 'required' => true, 'filterable' => true, 'help' => 'The address of the page without a slash in front, such as products.'],
                    ['id' => 'page_description', 'label' => 'Description', 'type' => 'longtext', 'list' => false, 'help' => 'What the page is about, for search results. An empty one takes the default of the site.'],
                    $part('page_header', 'Header', 'An empty one takes the default header of the site.'),
                    $part('page_footer', 'Footer', 'An empty one takes the default footer of the site.'),
                    $code('hyper_html', 'HTML', 'html', 'The HTML of the page. The editor fills it in.'),
                    $code('hyper_css', 'CSS', 'css', 'The CSS of the page. The editor fills it in.'),
                    $code('hyper_page_project_data', 'Project data', 'json', 'The editor fills this in.'),
                ],
                'hyper_title',
                'doc',
                optional: ['page_description', 'page_header', 'page_footer'],
                relations: ['page_header' => 'part', 'page_footer' => 'part'],
            ),
            new Blueprint(
                'part',
                lang('PagingSystem.part'),
                lang('PagingSystem.partModelText'),
                [
                    ['id' => 'hyper_title', 'label' => 'Name', 'type' => 'text', 'required' => true, 'help' => 'A name for the part, as the page form and the settings list it.'],
                    ['id' => 'part_kind', 'label' => 'Kind', 'type' => 'choice', 'widget' => 'select', 'choices' => [['value' => 'header', 'label' => 'Header'], ['value' => 'footer', 'label' => 'Footer']], 'default' => 'header', 'required' => true, 'help' => 'A header sits above a page and a footer below it.'],
                    $code('hyper_html', 'HTML', 'html', 'The HTML of the part. The editor fills it in.'),
                    $code('hyper_css', 'CSS', 'css', 'The CSS of the part. The editor fills it in.'),
                    $code('hyper_page_project_data', 'Project data', 'json', 'The editor fills this in.'),
                ],
                'hyper_title',
                'doc',
            ),
            new Blueprint(
                'asset',
                lang('PagingSystem.assets'),
                lang('PagingSystem.assetModelText'),
                [
                    ['id' => 'asset_label', 'label' => 'Label', 'type' => 'text', 'help' => 'A name for the asset. It is only shown here.'],
                    ['id' => 'asset_url', 'label' => 'File', 'type' => 'file', 'required' => true, 'help' => 'The file from the media library, or a link when the field is text.'],
                    ['id' => 'asset_type', 'label' => 'Type', 'type' => 'choice', 'widget' => 'select', 'choices' => [['value' => 'script', 'label' => 'Script'], ['value' => 'style', 'label' => 'Style']], 'default' => 'script', 'required' => true, 'help' => 'Script for JavaScript, Style for CSS.'],
                    ['id' => 'asset_placement', 'label' => 'Placement', 'type' => 'choice', 'widget' => 'select', 'choices' => [['value' => 'head', 'label' => 'Head'], ['value' => 'body', 'label' => 'Body']], 'default' => 'head', 'required' => true, 'help' => 'Where in the page the asset is loaded.'],
                ],
                'asset_label',
                'doc',
                ['asset_url' => ['text']],
            ),
        ];
    }
}
