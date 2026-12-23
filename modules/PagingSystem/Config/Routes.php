<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */
$routes->group('', ['namespace' => '\PagingSystem\Controllers'], static function ($routes) {
    $routes->get('/', 'Frontend');

    // @IMPORTANT: Ensure restricted routes are updated in the regex negative lookahead paths list to prevent them from being treated as dynamic pages.
    $routes->get(ENVIRONMENT === 'production' ? '^(?!test|public|auth|api|admin)(.*)$' : '^(?!test|public|auth|api|admin|.hyper-dev)(.*)$', 'Frontend');
});

$routes->group('admin', ['namespace' => '\PagingSystem\Controllers\Admin'], static function ($routes) {
    // The editor shows any entry by its id, so it is open to the groups that may save entries.
    $routes->get('editor', 'Editor', ['filter' => ['session', 'group:superadmin,admin,developer']]);

    $routes->group('ps', static function ($routes) {
        // This creates an entry, so it takes a group that may save one. The model id is the fourth URI segment.
        $routes->group('entries', ['filter' => ['session', 'group:superadmin,admin,developer', 'model-user-group:entries,3']], static function ($routes) {
            $routes->get('(:num)/new', 'Entries::new/$1');
        });

        $routes->group('api', ['namespace' => '\PagingSystem\Controllers\Admin\API'], static function ($routes) {
            $routes->group('assets', ['filter' => 'group-not:user'], static function ($routes) {
                $routes->post('upload', 'Assets::assetsUpload');
            });
        });
    });

    // The same groups that see this screen in the menu.
    $routes->group('settings', ['filter' => ['session', 'group:superadmin,developer']], static function ($routes) {
        $routes->get('paging-system', 'Settings');
        $routes->post('paging-system/update', 'Settings::update');
    });
});
