<?php

namespace PagingSystem\Controllers;

use CodeIgniter\Controller;
use CodeIgniter\Exceptions\PageNotFoundException;
use PagingSystem\Config\PagingSystem as PagingConfig;
use PagingSystem\Libraries\PageRenderer;
use PagingSystem\Libraries\Pages;

/**
 * Answers an address that no other route took, with the page that has it, or with the 404 page of the site. The page is kept
 * in the cache under the number that changes whenever anything is saved, so a saved change shows at once and a page that
 * did not change is made once.
 */
class Frontend extends Controller
{
    private const LIFETIME = 86400;

    public function index()
    {
        $config = config(PagingConfig::class);
        $path   = trim((string) service('request')->getPath(), '/');
        $home   = $path === '';
        $path   = $home ? $config->homePath : $path;

        $pages = new Pages(service('modules'), service('entryStore'), new \App\Data\WriteVersions());
        $query = (array) $this->request->getGet();

        $base  = 'ps_page_' . sha1($path) . '_' . $pages->version();
        $key   = $base;
        $found = cache($key);
        if (is_array($found) && ($found['dynamic'] ?? false)) {
            // The plain key holds a note that the page reads the query string, and the page is kept once per value of the
            // parameters it reads. A note from before the parameters were listed leaves the whole query in the key.
            $key  .= '_' . $this->queryKey($query, $found['params'] ?? null);
            $found = cache($key);
        }

        if (! is_array($found)) {
            $found = (new PageRenderer($pages))->render($path, $query);
            if ($found !== null) {
                if ($found['dynamic']) {
                    cache()->save($base, ['dynamic' => true, 'params' => $found['params'], 'html' => ''], self::LIFETIME);
                    $key = $base . '_' . $this->queryKey($query, $found['params']);
                }
                cache()->save($key, $found, self::LIFETIME);
            }
        }

        if (is_array($found) && isset($found['html']) && $found['html'] !== '') {
            return $this->response->setBody($found['html']);
        }

        if ($home) {
            // No page of the site is made for `/` yet, so the welcome page of the application is shown.
            return view('app');
        }

        throw PageNotFoundException::forPageNotFound();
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
