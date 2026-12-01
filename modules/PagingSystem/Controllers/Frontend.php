<?php

namespace PagingSystem\Controllers;

use Closure;
use CodeIgniter\Controller;
use CodeIgniter\Exceptions\PageNotFoundException;
use PagingSystem\Config\PagingSystem as PagingConfig;
use PagingSystem\Libraries\PageRenderer;
use PagingSystem\Libraries\Pages;
use PagingSystem\Libraries\SiteSettings;

/**
 * Answers an address that no other route took, with the page that has it, or with the page that the site shows for an
 * unknown address. The address of the home page leads to `/`, so the page has one address. A page is kept in the cache
 * under the number that changes whenever anything is saved, so a saved change shows at once and a page that did not
 * change is made once.
 */
class Frontend extends Controller
{
    private const LIFETIME = 86400;

    public function index()
    {
        $config = config(PagingConfig::class);
        $path   = trim((string) service('request')->getPath(), '/');
        $root   = $path === '';

        $pages    = new Pages(service('modules'), service('entryStore'), new \App\Data\WriteVersions());
        $site     = SiteSettings::read(service('settings'));
        $renderer = new PageRenderer($pages, $site);
        $query    = (array) $this->request->getGet();

        $found = $this->cached('ps_site_' . sha1($path) . '_' . $pages->version(), $query, static function () use ($pages, $site, $renderer, $config, $path, $root, $query): ?array {
            $page = $root ? $pages->home($site->homePage, $config->homePath) : $pages->find($path);
            if ($page === null) {
                return null;
            }
            if (! $root && $page['id'] === ($pages->home($site->homePage, $config->homePath)['id'] ?? null)) {
                return ['html' => '', 'dynamic' => false, 'params' => [], 'toRoot' => true];
            }

            return $renderer->compose($page, $query);
        });

        if ($found['toRoot'] ?? false) {
            // Temporary, because another page can be made the home page in the settings.
            return redirect()->to(base_url('/') . ($query === [] ? '' : '?' . http_build_query($query)), 302);
        }

        if (($found['html'] ?? '') !== '') {
            return $this->response->setBody($found['html']);
        }

        if ($root) {
            // No page of the site is made for `/` yet, so the welcome page of the application is shown.
            return view('app');
        }

        $missing = $site->notFoundPage === null ? null : $this->cached('ps_missing_' . $pages->version(), $query, static function () use ($pages, $site, $renderer, $query): ?array {
            $page = $pages->page((int) $site->notFoundPage);

            return $page === null ? null : $renderer->compose($page, $query);
        });

        if (($missing['html'] ?? '') !== '') {
            return $this->response->setStatusCode(404)->setBody($missing['html']);
        }

        throw PageNotFoundException::forPageNotFound();
    }

    /**
     * What is kept under a key, or else what the page is made into, which is then kept. Nothing is kept for null.
     *
     * @param array<string, mixed>                $query
     * @param Closure(): (array<string, mixed>|null) $make
     *
     * @return array<string, mixed>|null
     */
    private function cached(string $base, array $query, Closure $make): ?array
    {
        $key   = $base;
        $found = cache($key);
        if (is_array($found) && ($found['dynamic'] ?? false)) {
            // The plain key holds a note that the page reads the query string, and the page is kept once per value of the
            // parameters it reads. A note from before the parameters were listed leaves the whole query in the key.
            $key  .= '_' . $this->queryKey($query, $found['params'] ?? null);
            $found = cache($key);
        }
        if (is_array($found)) {
            return $found;
        }

        $found = $make();
        if ($found !== null) {
            if ($found['dynamic']) {
                cache()->save($base, ['dynamic' => true, 'params' => $found['params'], 'html' => ''], self::LIFETIME);
                $key = $base . '_' . $this->queryKey($query, $found['params']);
            }
            cache()->save($key, $found, self::LIFETIME);
        }

        return $found;
    }

    /**
     * What of the query string a page depends on, as a short text for its cache key. A parameter that the page does not read
     * is left out, so a tracking tag on a link does not make a copy of the page.
     *
     * @param array<string, mixed> $query
     * @param list<string>|null   $params The parameters the page reads, or null to take them all.
     */
    private function queryKey(array $query, ?array $params): string
    {
        if ($params === null) {
            return sha1(http_build_query($query));
        }

        $picked = [];
        foreach ($params as $name) {
            $value          = $query[$name] ?? '';
            $picked[$name] = is_scalar($value) ? (string) $value : '';
        }
        ksort($picked);

        return sha1(http_build_query($picked));
    }
}
