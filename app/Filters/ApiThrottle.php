<?php

namespace App\Filters;

use App\Libraries\ApiCors;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Limits how many requests one caller can make to the API in a minute, so a loop in someone's page cannot take the site
 * down. The argument is the limit, such as `api-throttle:60`, and 120 when it is left out.
 *
 * A caller is a delivery key or an access token (told apart by the `Authorization` header) or, with none, an address.
 * A person signed in with the admin session is not counted, since that is the admin screens calling their own site. This
 * means the filter has to come after `api-auth` on a route, which is what tells it who signed in. A preflight is not counted.
 */
class ApiThrottle implements FilterInterface
{
    public const PER_MINUTE = 120;

    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest || $request->is('OPTIONS')) {
            return null;
        }

        $limit  = max(1, (int) ($arguments[0] ?? self::PER_MINUTE));
        $header = trim($request->getHeaderLine('Authorization'));

        if ($header === '' && ApiAuthFilter::caller() !== null) {
            return null;
        }

        $caller    = $header !== '' ? 'header:' . hash('sha256', $header) : 'address:' . $request->getIPAddress();
        $throttler = service('throttler');

        if ($throttler->check(md5($caller . ':' . $limit), $limit, MINUTE)) {
            return null;
        }

        $wait = max(1, (int) ceil($throttler->getTokenTime()));

        return ApiCors::apply(
            service('response')
                ->setStatusCode(ResponseInterface::HTTP_TOO_MANY_REQUESTS)
                ->setHeader('Retry-After', (string) $wait)
                ->setJSON(['message' => lang('Filter.throttled', [$wait])])
        );
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null): void
    {
    }
}
