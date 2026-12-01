<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Cross-Origin Resource Sharing (CORS) Configuration
 *
 * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
 */
class Cors extends BaseConfig
{
    /**
     * The default CORS configuration.
     *
     * @var array{
     *      allowedOrigins: list<string>,
     *      allowedOriginsPatterns: list<string>,
     *      supportsCredentials: bool,
     *      allowedHeaders: list<string>,
     *      exposedHeaders: list<string>,
     *      allowedMethods: list<string>,
     *      maxAge: int,
     *  }
     */
    public array $default = [
        /**
         * Origins for the `Access-Control-Allow-Origin` header.
         *
         * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Access-Control-Allow-Origin
         *
         * E.g.:
         *   - ['http://localhost:8080']
         *   - ['https://www.example.com']
         */
        'allowedOrigins' => [],

        /**
         * Origin regex patterns for the `Access-Control-Allow-Origin` header.
         *
         * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Access-Control-Allow-Origin
         *
         * NOTE: A pattern specified here is part of a regular expression. It will
         *       be actually `#\A<pattern>\z#`.
         *
         * E.g.:
         *   - ['https://\w+\.example\.com']
         */
        'allowedOriginsPatterns' => [],

        /**
         * Weather to send the `Access-Control-Allow-Credentials` header.
         *
         * The Access-Control-Allow-Credentials response header tells browsers whether
         * the server allows cross-origin HTTP requests to include credentials.
         *
         * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Access-Control-Allow-Credentials
         */
        'supportsCredentials' => false,

        /**
         * Set headers to allow.
         *
         * The Access-Control-Allow-Headers response header is used in response to
         * a preflight request which includes the Access-Control-Request-Headers to
         * indicate which HTTP headers can be used during the actual request.
         *
         * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Access-Control-Allow-Headers
         */
        'allowedHeaders' => [],

        /**
         * Set headers to expose.
         *
         * The Access-Control-Expose-Headers response header allows a server to
         * indicate which response headers should be made available to scripts running
         * in the browser, in response to a cross-origin request.
         *
         * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Access-Control-Expose-Headers
         */
        'exposedHeaders' => [],

        /**
         * Set methods to allow.
         *
         * The Access-Control-Allow-Methods response header specifies one or more
         * methods allowed when accessing a resource in response to a preflight
         * request.
         *
         * E.g.:
         *   - ['GET', 'POST', 'PUT', 'DELETE']
         *
         * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Access-Control-Allow-Methods
         */
        'allowedMethods' => [],

        /**
         * Set how many seconds the results of a preflight request can be cached.
         *
         * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Access-Control-Max-Age
         */
        'maxAge' => 7200,
    ];

    /**
     * The content API, which a website or an app on another address calls from the browser. It reads, so it takes GET and the
     * preflight, and it takes no cookies, since a key or a token travels in the `Authorization` header. The origins come from
     * the `Api.allowedOrigins` setting, one per line or separated by commas, and every origin is allowed while it is empty.
     */
    public array $api = [
        'allowedOrigins'         => ['*'],
        'allowedOriginsPatterns' => [],
        'supportsCredentials'    => false,
        'allowedHeaders'         => ['Authorization', 'Content-Type', 'If-None-Match'],
        'exposedHeaders'         => ['ETag', 'Retry-After'],
        'allowedMethods'         => ['GET', 'OPTIONS'],
        'maxAge'                 => 7200,
    ];

    /**
     * The origins in the text of the setting, such as `https://example.com`, or `*` when the setting is empty. A line that
     * is not an origin (a path, a missing scheme) is left out. Text with no origin in it allows none, so a typo closes the
     * API and never opens it to every site.
     *
     * @return list<string>
     */
    public static function origins(mixed $text): array
    {
        $words = preg_split('/[\s,]+/', is_string($text) ? $text : '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return ['*'];
        }

        $found = [];
        foreach ($words as $origin) {
            if (preg_match('#^https?://[^/\s]+$#i', $origin) === 1) {
                $found[] = strtolower($origin);
            }
        }

        return array_values(array_unique($found));
    }

    function __construct()
    {
        parent::__construct();

        try {
            helper('setting');
            $this->api['allowedOrigins'] = self::origins(setting('Api.allowedOrigins'));
        } catch (\Throwable) {
            // The settings table does not exist before the install, and every origin stays allowed then.
        }

        // Add your non-production CORS configurations here, if needed. For example:
        if (ENVIRONMENT !== 'production') {
            $this->default['allowedOrigins'][] = 'http://localhost:1000';
            log_message('debug', json_encode($this->default));
        }
    }
}
