<?php

namespace PagingSystem\Controllers;

use App\Modules\Blueprints;
use App\Modules\ModuleController;
use InvalidArgumentException;
use PagingSystem\Libraries\Pages;
use PagingSystem\Libraries\SiteSettings;
use Throwable;

/**
 * The settings of the site and the models the page module works with. For each of its blueprints the screen shows the
 * model that is chosen, the models that fit and could be chosen, and a button that makes a model when none fits yet.
 *
 * The settings of the site put HTML on every page, so a person needs to change the entries of the page model to save them.
 */
class Settings extends ModuleController
{
    private const KEYS = ['page', 'part', 'asset'];

    /**
     * The order the choices are saved in. A page model fits only when it points at the part model, so that one goes first.
     */
    private const SAVE_ORDER = ['part', 'page', 'asset'];

    public function index()
    {
        return $this->screen(SiteSettings::read(service('settings')));
    }

    public function site()
    {
        if (! $this->maySetSite()) {
            return $this->leave(base_url('admin/settings/paging-system'), lang('PagingSystem.siteNotAllowed'));
        }

        // The head code and the scripts run on every page, so only a person who may use unfiltered HTML changes them. Anyone else saves the rest.
        $posted = (array) $this->request->getPost();
        if (! $this->mayCode()) {
            $stored             = SiteSettings::read(service('settings'));
            $posted['headCode'] = $stored->headCode;
            // The scripts are kept as they are stored, and only the style sheets of the form are taken.
            $sheets             = array_filter(is_array($posted['assets'] ?? null) ? $posted['assets'] : [], static fn (mixed $row): bool => is_array($row) && ($row['type'] ?? '') !== 'script');
            $scripts            = array_filter($stored->assets, static fn (array $asset): bool => $asset['type'] === 'script');
            $posted['assets']   = [...array_values($sheets), ...array_values($scripts)];
        }
        $site     = SiteSettings::from($posted);
        $problems = $site->problems();
        if ($problems !== []) {
            $this->response->setStatusCode(422);

            return $this->screen($site, array_map(static fn (string $key): string => lang('PagingSystem.' . $key), $problems));
        }

        $site->save(service('settings'));
        // Every page is made with these settings, so every kept page is stale.
        (new \App\Data\WriteVersions())->bumpGlobal();

        return $this->leave(base_url('admin/settings/paging-system'), lang('PagingSystem.siteSaved'), 'ok');
    }

    private function mayCode(): bool
    {
        return $this->allowed('html.unfiltered');
    }

    private function maySetSite(): bool
    {
        $model = service('modules')->modelOf('PagingSystem', 'page');

        return $model !== null && $this->allowed('entries.update', $model);
    }

    /**
     * @param list<string> $errors What stood in the way of saving the settings of the site.
     */
    private function screen(SiteSettings $site, array $errors = []): string
    {
        $blueprints = $this->blueprints();
        $rows       = [];
        foreach (self::KEYS as $key) {
            $blueprint = $blueprints->find('PagingSystem', $key);
            $fitting   = $blueprints->fitting('PagingSystem', $blueprint);
            $current   = service('modules')->modelOf('PagingSystem', $key);
            $rows[]    = [
                'key'         => $key,
                'label'       => $blueprint->label,
                'description' => $blueprint->description,
                'fitting'     => $fitting,
                'current'     => $current,
                // A chosen model that was deleted, or changed so it no longer fits, is not a choice any more.
                'valid'       => $current !== null && in_array($current, array_column($fitting, 'id'), true),
            ];
        }

        $pages = new Pages(service('modules'), service('entryStore'), new \App\Data\WriteVersions());
        $may   = $this->maySetSite();

        return $this->page('PagingSystem\Views\settings', [
            'title'  => lang('PagingSystem.moduleName'),
            'crumbs' => [[lang('Admin.settings'), base_url('admin/settings')], [lang('PagingSystem.moduleName'), null]],
            'rows'   => $rows,
            // Null when this person may not change them, which includes a site with no page model.
            'site'    => $may ? $site : null,
            'pages'   => $may ? $pages->choices() : [],
            'headers' => $may ? $pages->partChoices('header') : [],
            'footers' => $may ? $pages->partChoices('footer') : [],
            'mayCode' => $this->mayCode(),
            'errors' => $errors,
            'urls'   => ['save' => base_url('admin/settings/paging-system'), 'make' => base_url('admin/settings/paging-system/make/'), 'site' => base_url('admin/settings/paging-system/site')],
        ]);
    }

    public function update()
    {
        $blueprints = $this->blueprints();
        $posted     = (array) $this->request->getPost('models');
        $changed    = 0;

        foreach (self::SAVE_ORDER as $key) {
            $id = $posted[$key] ?? '';
            if ($id === '' || ! ctype_digit((string) $id)) {
                continue;
            }

            $fitting = array_column($blueprints->fitting('PagingSystem', $blueprints->find('PagingSystem', $key)), 'id');
            if (! in_array((int) $id, $fitting, true)) {
                return $this->leave(base_url('admin/settings/paging-system'), lang('PagingSystem.modelDoesNotFit'));
            }
            if (service('modules')->modelOf('PagingSystem', $key) !== (int) $id) {
                service('modules')->useModel('PagingSystem', $key, (int) $id);
                $changed++;
            }
        }

        // Pages are kept in the cache under the number of the last save, and a new choice of model changes which entries make them.
        if ($changed > 0) {
            (new \App\Data\WriteVersions())->bumpGlobal();
        }

        return $this->leave(base_url('admin/settings/paging-system'), lang($changed > 0 ? 'PagingSystem.modelsSaved' : 'PagingSystem.nothingChanged'), 'ok');
    }

    public function make($key = '')
    {
        if (! in_array($key, self::KEYS, true)) {
            return $this->leave(base_url('admin/settings/paging-system'), lang('PagingSystem.noSuchModel'));
        }

        try {
            $blueprints = $this->blueprints();
            $blueprints->make('PagingSystem', $blueprints->find('PagingSystem', $key), (int) auth()->id());
        } catch (InvalidArgumentException $e) {
            return $this->leave(base_url('admin/settings/paging-system'), $e->getMessage());
        } catch (Throwable $e) {
            // The model is saved and then registered with the engine, and a failure of the second part is finished later.
            log_message('error', 'The page module could not finish making a model. {message}', ['message' => $e->getMessage()]);

            return $this->leave(base_url('admin/settings/paging-system'), lang('PagingSystem.modelNotMade'));
        }

        (new \App\Data\WriteVersions())->bumpGlobal();

        return $this->leave(base_url('admin/settings/paging-system'), lang('PagingSystem.modelMade'), 'ok');
    }

    private function blueprints(): Blueprints
    {
        return new Blueprints(service('modelStore'), service('modules'));
    }
}
