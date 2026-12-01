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
 * A caller is the delivery key or the access token that signed in, named by its row so that no spelling of the header gives
 * a second bucket, or an address when no credential signed in. A person signed in with the admin session is not counted,
 * since that is the admin screens calling their own site. This means the filter has to come after `api-auth` on a route,
 * which is what tells it who signed in. A preflight is not counted. A request that sent a bad credential never reaches it,
 * and the credentials are too long to guess.
 */
class ApiThrottle implements FilterInterface
{
    public const PER_MINUTE = 120;

    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest || $request->is('OPTIONS')) {
            return null;
        }

        $limit    = max(1, (int) ($arguments[0] ?? self::PER_MINUTE));
        $identity = ApiAuthFilter::identity();

        // Nothing but the admin session signed in, and that is the admin screens calling their own site.
        if ($identity === null && ApiAuthFilter::caller() !== null) {
            return null;
        }

        $caller    = $identity ?? 'address:' . $request->getIPAddress();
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
