<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */
// The chat hands entry content to the AI model and can create entries, so it is open to the groups that may save them.
$routes->group('admin', ['namespace' => '\Voltic\Controllers', 'filter' => ['session', 'group:superadmin,admin,developer']], static function ($routes) {
    $routes->get('voltic', 'Voltic');
    $routes->post('voltic/ask', 'Voltic::ask');
});
