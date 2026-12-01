<?php

namespace App\Filters;

use App\Data\ApiCaller;
use App\Data\ApiKeys;
use App\Data\UserCaller;
use App\Libraries\ApiCors;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Authentication\Authenticators\AccessTokens;
use CodeIgniter\Shield\Entities\AccessToken;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserIdentityModel;

/**
 * Signs the caller of an API route in, by access token or by the admin session.
 *
 * A request with an `Authorization` header is checked as a token and never falls back to the
 * session. A request without one is signed in from the browser's cookies, which is how the
 * admin screens call the API. Any other request gets a 401, unless the route passes `optional`.
 *
 * Arguments, in any order:
 *  - A scope such as `entries.read`, which a token must carry. A session has no scopes and skips it.
 *  - `optional`, which lets a caller without credentials through as a visitor.
 *  - `key`, which lets a delivery key (`Authorization: Bearer hk_...`) use the route. Without it a key is refused, so a key
 *    can reach only the routes made for it. A scope that starts with `content.` is checked on a key as it is. A person's
 *    access token must carry `entries.read` for it, and a session has no scopes, so the roles decide what they may read.
 *
 * A token also needs a user in one of the staff groups, as the token API has required from the start.
 * A token past its `expires` date is refused, and so is a token that has no date at all.
 */
class ApiAuthFilter implements FilterInterface
{

    /**
     * The name of the tokens that `api/v1/auth/login` hands out.
     */
    public const LOGIN_TOKEN = 'api-login';

    /**
     * How many days a token works.
     */
    public const TOKEN_DAYS = 30;

    private static ?User $caller = null;

    private static ?ApiCaller $apiCaller = null;

    private static ?string $identity = null;

    /**
     * Make an access token that this filter will accept, which means one with an expiry date.
     *
     * Shield's own `generateAccessToken` takes no date, so the date goes on the row afterwards.
     *
     * @param list<string> $scopes
     */
    public static function issueToken(User $user, string $name, array $scopes): AccessToken
    {
        $token   = $user->generateAccessToken($name, $scopes);
        $expires = Time::now()->addDays(self::TOKEN_DAYS);

        model(UserIdentityModel::class)->update($token->id, ['expires' => $expires->format('Y-m-d H:i:s')]);
        $token->expires = $expires;

        return $token;
    }

    /**
     * The user this filter signed in for the current request, or null for a visitor.
     *
     * Controllers read the caller here. Asking `auth()` about a visitor would start a session
     * or log a failed token attempt for every anonymous request.
     */
    public static function caller(): ?User
    {
        return self::$caller;
    }

    /**
     * What the credential of the current request stands for, such as `key:4` or `token:12`, or null when nobody signed in
     * with a credential. It names the row that was found, so every way of writing the same header gives the same answer.
     */
    public static function identity(): ?string
    {
        return self::$identity;
    }

    /**
     * Whoever the filter signed in for the current request, a person or a delivery key, or null for a visitor.
     */
    public static function apiCaller(): ?ApiCaller
    {
        return self::$apiCaller;
    }

    public function before(RequestInterface $request, $arguments = null)
    {
        self::$caller    = null;
        self::$apiCaller = null;
        self::$identity  = null;

        if (! $request instanceof IncomingRequest) {
            return;
        }

        helper(['cookie', 'setting']);

        $arguments ??= [];
        $optional  = in_array('optional', $arguments, true);
        $takesKey  = in_array('key', $arguments, true);
        $scopes    = array_values(array_diff($arguments, ['optional', 'key']));

        $header = $request->getHeaderLine(setting('Auth.authenticatorHeader')['tokens'] ?? 'Authorization');
        if ($header !== '' && ApiKeys::claimsKey($header)) {
            return $takesKey ? $this->signInByKey($header, $scopes) : $this->deny(ResponseInterface::HTTP_FORBIDDEN, lang('Filter.keyNotAccepted'));
        }
        if ($header !== '') {
            // A token has no content scopes, so reading content takes the scope that reads entries.
            $asked = array_map(static fn (string $scope): string => str_starts_with($scope, 'content.') ? 'entries.read' : $scope, $scopes);

            return $this->signInByToken($header, array_values(array_unique($asked)));
        }

        if ($this->hasLoginCookie($request)) {
            $session = auth('session')->getAuthenticator();

            if ($session->loggedIn()) {
                $user = $session->getUser();

                if ($user->isBanned()) {
                    return $this->deny(ResponseInterface::HTTP_FORBIDDEN, $user->getBanMessage() ?? lang('Auth.logOutBannedUser'));
                }

                if (setting('Auth.recordActiveDate')) {
                    $session->recordActiveDate();
                }
                self::$caller    = $user;
                self::$apiCaller = new UserCaller($user, service('modelAccess'));

                return;
            }
        }

        if (! $optional) {
            return $this->deny(ResponseInterface::HTTP_UNAUTHORIZED, lang('Filter.loginRequired'));
        }
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null): void
    {
    }

    /**
     * @param list<string> $scopes
     */
    private function signInByToken(string $header, array $scopes): ?ResponseInterface
    {
        /** @var AccessTokens $authenticator */
        $authenticator = auth('tokens')->getAuthenticator();

        if (! $authenticator->attempt(['token' => $header])->isOK()) {
            return $this->deny(ResponseInterface::HTTP_UNAUTHORIZED, lang('Auth.badToken'));
        }

        $user = $authenticator->getUser();

        // Shield stores an expiry date and never reads it, so the check is made here.
        // A token without a date is treated as expired, whatever its name, so no token works forever.
        $expires = $user->currentAccessToken()?->expires;
        if ($expires === null || ! Time::now()->isBefore($expires)) {
            $authenticator->logout();

            return $this->deny(ResponseInterface::HTTP_UNAUTHORIZED, lang('Filter.tokenExpired'));
        }

        if (! $user->isActivated()) {
            $authenticator->logout();

            return $this->deny(ResponseInterface::HTTP_FORBIDDEN, lang('Auth.activationBlocked'));
        }

        if ($user->isBanned()) {
            $authenticator->logout();

            return $this->deny(ResponseInterface::HTTP_FORBIDDEN, $user->getBanMessage() ?? lang('Auth.logOutBannedUser'));
        }

        foreach ($scopes as $scope) {
            if ($user->tokenCant($scope)) {
                return $this->deny(ResponseInterface::HTTP_FORBIDDEN, lang('Filter.apiNotAllowed'));
            }
        }

        if (! service('permissions')->can($user, 'api.access')) {
            return $this->deny(ResponseInterface::HTTP_FORBIDDEN, lang('Filter.apiNotAllowed'));
        }

        if (setting('Auth.recordActiveDate')) {
            $authenticator->recordActiveDate();
        }
        self::$caller    = $user;
        self::$apiCaller = new UserCaller($user, service('modelAccess'));
        self::$identity  = 'token:' . (int) $user->currentAccessToken()?->id;

        return null;
    }

    /**
     * @param list<string> $scopes
     */
    private function signInByKey(string $header, array $scopes): ?ResponseInterface
    {
        $keys = service('apiKeys');
        $key  = ApiKeys::fromHeader($header);
        $row  = $key === null ? null : $keys->find($key);
        if ($row === null) {
            return $this->deny(ResponseInterface::HTTP_UNAUTHORIZED, lang('Filter.keyInvalid'));
        }

        $state = ApiKeys::state($row);
        if ($state !== 'ok') {
            return $this->deny(ResponseInterface::HTTP_UNAUTHORIZED, lang($state === 'revoked' ? 'Filter.keyRevoked' : 'Filter.keyExpired'));
        }

        $caller = ApiKeys::caller($row, service('modelStore')->allIds());
        foreach ($scopes as $scope) {
            if (! $caller->hasScope($scope)) {
                return $this->deny(ResponseInterface::HTTP_FORBIDDEN, lang('Filter.keyNotAllowed'));
            }
        }

        $keys->touch((int) $row['id']);
        self::$apiCaller = $caller;
        self::$identity  = 'key:' . (int) $row['id'];

        return null;
    }

    /**
     * Tell whether the browser sent a cookie that could carry a login. Checking first keeps a
     * request without one from starting a session.
     */
    private function hasLoginCookie(IncomingRequest $request): bool
    {
        $remember = setting('Auth.sessionConfig')['rememberCookieName'] ?? 'remember';

        return $request->getCookie(config('Session')->cookieName) !== null || get_cookie($remember) !== null;
    }

    private function deny(int $status, string $message): ResponseInterface
    {
        return ApiCors::apply(service('response')->setStatusCode($status)->setJSON(['message' => $message]));
    }
}
