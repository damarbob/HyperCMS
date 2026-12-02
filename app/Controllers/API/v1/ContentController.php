<?php

namespace App\Controllers\API\v1;

use App\Data\ApiCaller;
use App\Data\Content\Delivery;
use App\Data\WriteVersions;
use App\Filters\ApiAuthFilter;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * What the content endpoints share: who is calling, which model a path names, and how an answer is cached.
 *
 * The routes put these behind `api-auth:key,content.read`, so a caller is a delivery key, an access token or the admin
 * session. A person also needs the right to use the API, as for the staff API.
 */
abstract class ContentController extends ApiController
{
    /**
     * How many seconds a site or a cache in front of the API may keep a published answer without asking.
     */
    private const MAX_AGE = 60;

    /**
     * Refuse a person who may not use the API. A key was checked by the filter.
     */
    protected function guard(): ?ResponseInterface
    {
        $user = $this->caller();
        if ($user !== null && ! service('permissions')->can($user, 'api.access')) {
            return $this->deny(ResponseInterface::HTTP_FORBIDDEN, lang('Content.notAllowed'));
        }

        return null;
    }

    protected function apiCaller(): ApiCaller
    {
        // The filter signed someone in, or the route would have answered 401.
        return ApiAuthFilter::apiCaller();
    }

    /**
     * The live model a path names by handle or by id, when the caller may read it. A model the caller may not read is
     * answered as if it did not exist.
     *
     * @return array<string, mixed>|null
     */
    protected function model(string $reference): ?array
    {
        $store = service('modelStore');
        $row   = ctype_digit($reference) ? $store->findArray((int) $reference) : $store->findByHandle($reference);

        return $row && $this->apiCaller()->canRead((int) $row['id']) ? $row : null;
    }

    /**
     * What the answer to this request depends on. It holds no part of the answer itself.
     *
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    protected function dependsOn(array $more = []): array
    {
        $versions = new WriteVersions();
        $user     = $this->caller();

        return $more + [
            'path'    => $this->request->getUri()->getPath(),
            'query'   => $this->request->getGet() ?? [],
            'who'     => ApiAuthFilter::identity() ?? ('session:' . (int) ($user?->id ?? 0)),
            'global'  => $versions->global(),
            'app'     => config('Hyper')->appVersion,
        ];
    }

    /**
     * Answer 304 when the caller already holds this answer, or null when the answer has to be made.
     */
    protected function unchanged(string $etag, bool $preview): ?ResponseInterface
    {
        if (! Delivery::matches($this->request->getHeaderLine('If-None-Match'), $etag)) {
            return null;
        }

        return $this->cacheHeaders($this->response->setStatusCode(ResponseInterface::HTTP_NOT_MODIFIED), $etag, $preview);
    }

    /**
     * Answer 200 with the body, the tag and the cache headers.
     *
     * @param array<string, mixed> $body
     */
    protected function deliver(array $body, string $etag, bool $preview): ResponseInterface
    {
        return $this->cacheHeaders($this->response->setJSON($body), $etag, $preview);
    }

    /**
     * A published answer to a delivery key may be kept by any cache for a minute. An answer to a person, who signed in with a
     * cookie or a token, stays with their own browser, and a preview is never kept. The answer depends on who asked, so a
     * cache in front keeps one copy for each `Authorization` header.
     */
    private function cacheHeaders(ResponseInterface $response, string $etag, bool $preview): ResponseInterface
    {
        $shared = ! $preview && str_starts_with((string) ApiAuthFilter::identity(), 'key:');

        // The framework starts every response with its own no-cache value, which would be joined to this one.
        return $response
            ->removeHeader('Cache-Control')
            ->setHeader('ETag', $etag)
            ->setHeader('Cache-Control', $preview ? 'private, no-store' : ($shared ? 'public' : 'private') . ', max-age=' . self::MAX_AGE)
            ->setHeader('Vary', 'Authorization');
    }

    /**
     * The ids of the fields of a model that the module which chose it keeps out of the API.
     *
     * @return list<string>
     */
    protected function privateFields(int $modelId): array
    {
        return service('modules')->privateFields($modelId);
    }

    /**
     * The live models by id, with the handle and slug field the serializer names them by.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function modelsById(): array
    {
        $models = [];
        foreach (service('modelStore')->allArray() as $row) {
            $models[(int) $row['id']] = $row;
        }

        return $models;
    }
}
