<?php

namespace App\Controllers\Admin;

use App\Controllers\AdminController;

/**
 * The settings of the signed-in person, and for people who manage settings, the settings of the site.
 */
class Settings extends AdminController
{
    private const PER_PAGE = [10, 25, 50, 100];

    /**
     * The most characters the name of the site may have.
     */
    private const SITE_NAME = 60;

    public function index()
    {
        return $this->form('', 200);
    }

    public function update()
    {
        $post    = $this->request->getPost();
        $perPage = (int) ($post['general_datatable_entries_per_page'] ?? 0);

        if (! in_array($perPage, self::PER_PAGE, true)) {
            return $this->form(lang('Admin.settingsInvalid'), 422);
        }

        // A site setting is read only from a person who manages settings, and one the form did not send stays as it is.
        $siteName = null;
        if ($this->manages() && is_string($post['site_name'] ?? null)) {
            $siteName = trim($post['site_name']);
            if ($siteName === '' || ! mb_check_encoding($siteName, 'UTF-8') || mb_strlen($siteName) > self::SITE_NAME || preg_match('/[\x00-\x1F\x7F]/', $siteName) === 1) {
                return $this->form(lang('Profile.siteNameInvalid'), 422, $post);
            }
        }

        // Without a sender no code can be sent, and nobody could finish signing in. A form that finds two-factor already on
        // is let through, so the rest of the settings can still be saved.
        if ($this->manages() && ! empty($post['two_factor']) && ! service('settings')->get('Hyper.twoFactor') && ! $this->hasSender()) {
            return $this->form(lang('Profile.twoFactorNeedsSender'), 422, $post);
        }

        service('settings')->set('App.datatableEntriesPerPage', $perPage, 'user:' . user_id());

        // The site settings are for the people who manage settings, and a form from anyone else cannot change them.
        if ($this->manages()) {
            service('settings')->set('Hyper.twoFactor', ! empty($post['two_factor']));

            // Saved only when it changes, so a site that never renamed itself keeps following its configuration.
            if ($siteName !== null && $siteName !== site_name()) {
                service('settings')->set('Hyper.appName', $siteName);
            }

            // The form sends 0 before the switch, so a form that has neither leaves registration as it is. It is saved only
            // when it changes, because a saved value wins over `.env` from then on.
            if (isset($post['registration']) && ! empty($post['registration']) !== (bool) setting('Auth.allowRegistration')) {
                service('settings')->set('Auth.allowRegistration', ! empty($post['registration']));
            }
        }

        return redirect()->to(base_url('admin/settings'))->with('success', lang('Admin.settingsSuccessfullySaved'));
    }

    private function hasSender(): bool
    {
        return trim((string) service('settings')->get('Email.fromEmail')) !== '';
    }

    private function manages(): bool
    {
        try {
            return can('settings.manage');
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $typed What a refused form held, so the person does not type it again.
     */
    private function form(string $error, int $status, array $typed = [])
    {
        $this->data = array_merge($this->data, [
            'title'     => lang('Admin.settings'),
            'crumbs'    => [[lang('Admin.settings'), null]],
            'perPage'   => (int) (service('settings')->get('App.datatableEntriesPerPage', 'user:' . user_id()) ?: 25),
            'perPages'  => self::PER_PAGE,
            'manages'   => $this->manages(),
            'twoFactor' => (bool) service('settings')->get('Hyper.twoFactor'),
            'hasSender' => $this->hasSender(),
            'siteName'  => is_string($typed['site_name'] ?? null) ? $typed['site_name'] : site_name(),
            'registration' => isset($typed['registration']) ? ! empty($typed['registration']) : (bool) setting('Auth.allowRegistration'),
            'error'     => $error,
        ]);

        return $this->response->setStatusCode($status)->setBody(view('admin/settings', $this->data));
    }
}
