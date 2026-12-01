<?php

namespace App\Libraries;

use CodeIgniter\HTTP\Cors;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Puts the CORS headers of the `api` group on a response that a filter sends itself. The CORS filter adds them after the
 * controller, and a filter that refuses a request answers before that, so without this a browser would hide the reason for
 * a 401 or a 429 from the page that made the call.
 */
final class ApiCors
{
    public static function apply(ResponseInterface $response): ResponseInterface
    {
        $request = service('request');
        if (! $request instanceof IncomingRequest) {
            return $response;
        }

        return Cors::factory('api')->addResponseHeaders($request, $response);
    }
}
