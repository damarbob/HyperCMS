<?php

namespace App\Controllers\API\v1;

use App\Controllers\API\v1\ApiController;
use App\Data\Entries\SecretFields;
use CodeIgniter\HTTP\ResponseInterface;

class Models extends ApiController
{
    public function index()
    {
        $caller      = $this->caller();
        $permissions = service('permissions');

        // A token was checked for this by the filter, and a signed-in browser session is checked here.
        if ($caller === null || ! $permissions->can($caller, 'api.access')) {
            return $this->deny(ResponseInterface::HTTP_FORBIDDEN, 'This account or token cannot read models.');
        }

        // Someone who manages models gets every model. Anyone else gets the models their roles may read, as in the admin menu.
        $manage = $permissions->can($caller, 'models.manage');
        $post   = $this->request->getPost();

        // The trash lists deleted models, which only someone who manages models may see.
        $trash = $post['trash'] ?? false;
        if (! $manage && $trash && $trash != 'false') {
            return $this->deny(ResponseInterface::HTTP_FORBIDDEN, 'This account or token cannot read deleted models.');
        }

        // The DataTables POST parameters go to the store. A search leaves the field definitions out, since it would match the
        // default of a password field that the rows below no longer show.
        $list = service('modelStore')->dataTable($post, $manage ? [] : service('modelAccess')->hiddenIds($caller), false);

        // A default is a value too, so the one of a password field is not handed out.
        foreach ($list['data'] as $index => $row) {
            if (isset($row['fields'])) {
                $list['data'][$index]['fields'] = SecretFields::withoutDefaults((string) $row['fields']);
            }
        }

        return $this->response->setJSON($list);
    }
}
