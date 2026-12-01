<?php

namespace Config;

use App\Filters\ApiAuthFilter;
use App\Filters\ApiThrottle;
use App\Filters\AbilityFilter;
use App\Filters\InstallRedirect;
use App\Filters\UpgradeRedirect;
use CodeIgniter\Config\Filters as BaseFilters;
use CodeIgniter\Filters\Cors;
use CodeIgniter\Filters\CSRF;
use CodeIgniter\Filters\DebugToolbar;
use CodeIgniter\Filters\ForceHTTPS;
use CodeIgniter\Filters\Honeypot;
use CodeIgniter\Filters\InvalidChars;
use CodeIgniter\Filters\PageCache;
use CodeIgniter\Filters\PerformanceMetrics;
use CodeIgniter\Filters\SecureHeaders;

class Filters extends BaseFilters
{
    /**
     * Configures aliases for Filter classes to
     * make reading things nicer and simpler.
     *
     * @var array<string, class-string|list<class-string>>
     *
     * [filter_name => classname]
     * or [filter_name => [classname1, classname2, ...]]
     */
    public array $aliases = [
        'csrf'          => CSRF::class,
        'toolbar'       => DebugToolbar::class,
        'honeypot'      => Honeypot::class,
        'invalidchars'  => InvalidChars::class,
        'secureheaders' => SecureHeaders::class,
        'cors'          => Cors::class,
        'forcehttps'    => ForceHTTPS::class,
        'pagecache'     => PageCache::class,
        'performance'   => PerformanceMetrics::class,

        // Hyper
        'can'           => AbilityFilter::class,
        'api-auth'      => ApiAuthFilter::class,
        'api-throttle'  => ApiThrottle::class,
        'install'       => InstallRedirect::class,
        'upgrade'       => UpgradeRedirect::class,
    ];

    /**
     * List of special required filters.
     *
     * The filters listed here are special. They are applied before and after
     * other kinds of filters, and always applied even if a route does not exist.
     *
     * Filters set by default provide framework functionality. If removed,
     * those functions will no longer work.
     *
     * @see https://codeigniter.com/user_guide/incoming/filters.html#provided-filters
     *
     * @var array{before: list<string>, after: list<string>}
     */
    public array $required = [
        'before' => [
            'forcehttps', // Force Global Secure Requests
            'pagecache',  // Web Page Caching
        ],
        'after' => [
            'pagecache',   // Web Page Caching
            'performance', // Performance Metrics
            'toolbar',     // Debug Toolbar
        ],
    ];

    /**
     * List of filter aliases that are always
     * applied before and after every request.
     *
     * @var array<string, array<string, array<string, string>>>|array<string, list<string>>
     */
    public array $globals = [
        'before' => [
            // While the site waits to be installed, every address leads to the install page.
            'install',
            // While the data of the site is behind the code, every address leads to the upgrade page.
            'upgrade',
            // A file of the library is only read. Leaving it out keeps the session from starting, so a cache may keep the file.
            'csrf' => ['except' => ['api/*', 'admin/access-token/*', 'media/*', 'hyper/tick']],
            // 'honeypot',
            // 'invalidchars',
        ],
        'after' => [
            // 'honeypot',
            // 'secureheaders',
        ],
    ];

    /**
     * List of filter aliases that works on a
     * particular HTTP method (GET, POST, etc.).
     *
     * Example:
     * 'POST' => ['foo', 'bar']
     *
     * If you use this, you should disable auto-routing because auto-routing
     * permits any HTTP method to access a controller. Accessing the controller
     * with a method you don't expect could bypass the filter.
     *
     * @var array<string, list<string>>
     */
    public array $methods = [];

    /**
     * List of filter aliases that should run on any
     * before or after URI patterns.
     *
     * Example:
     * 'isLoggedIn' => ['before' => ['account/*', 'profiles/*']]
     *
     * @var array<string, array<string, list<string>>>
     */
    public array $filters = [
        // 'session' => [
        //     'before' => [
        //         'admin/*',
        //     ]
        // ],
        // 'chain' => [
        //     'before' => [
        //         'api/*'
        //     ]
        // ],
        'auth-rates' => [
            'before' => [
                'auth/*',
                'api/v1/auth/*',
            ]
        ],
        // The pages where a signed-in person acts may not be framed by another site, which could trick them into clicking.
        // The public site and the API keep their own headers.
        'secureheaders' => [
            'after' => [
                'admin',
                'admin/*',
                'auth/*',
                'install',
                'install/*',
                'upgrade',
                'upgrade/*',
            ]
        ],
    ];

    public function __construct()
    {
        parent::__construct();
    }
}
