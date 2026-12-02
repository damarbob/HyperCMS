<?php

namespace PagingSystem\Controllers;

use App\Controllers\API\v1\ContentController;
use App\Data\Content\Delivery;
use PagingSystem\Libraries\SiteSettings;

/**
 * `GET site`, the settings of the site for a website that builds its own pages from the content API: the language, the title
 * pattern, the default description and the meta tags, the scripts and styles, the head code, and the ids of the home page, the
 * page of an unknown address and the default header and footer. The models of the pages and the parts are named by the handles
 * that `content/{model}` takes.
 */
class Site extends ContentController
{
    public function index()
    {
        if ($denied = $this->guard()) {
            return $denied;
        }

        // The settings bump the global write version when they are saved, and the answer depends on it.
        $etag = Delivery::etag($this->dependsOn());
        if ($unchanged = $this->unchanged($etag, false)) {
            return $unchanged;
        }

        $handles = array_column(service('modelStore')->allArray(), 'handle', 'id');
        $handle  = static function (?int $id) use ($handles): ?string {
            return $id === null ? null : (($handles[$id] ?? '') !== '' ? (string) $handles[$id] : (string) $id);
        };
        $modules = service('modules');

        // A model the caller may not read is not named, so the answer does not tell what the key cannot reach.
        $named = fn (string $key): ?string => ($id = $modules->modelOf('PagingSystem', $key)) !== null && $this->apiCaller()->canRead($id) ? $handle($id) : null;

        return $this->deliver(['data' => SiteSettings::read(service('settings'))->forApi($named('page'), $named('part')), 'meta' => (object) []], $etag, false);
    }
}
