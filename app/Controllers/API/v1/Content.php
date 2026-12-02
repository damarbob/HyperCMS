<?php

namespace App\Controllers\API\v1;

use App\Data\Content\ContentRequest;
use App\Data\Content\Delivery;
use App\Data\Content\EntrySerializer;
use App\Data\Entries\EntryStatus;
use App\Data\Entries\FieldFilters;
use App\Data\Entries\ScanLimitExceeded;
use App\Data\Entries\SecretFields;
use App\Data\WriteVersions;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use RuntimeException;
use StarDust\Filter\Ast\AndNode;
use StarDust\Filter\Ast\FilterNode;
use StarDust\Filter\QueryFilterValidationException;
use Throwable;

/**
 * The entries of a model for a website or an app, as typed JSON.
 *
 * `GET content/{model}` lists, `GET content/{model}/{id}` gives one entry and `GET content/{model}/slug/{slug}` finds one
 * by the slug field of its model. `{model}` is the handle of the model or its id. A caller sees only the models it may
 * read, and a model it may not read is answered like one that does not exist. See `ContentRequest` for the query string.
 *
 * Only published entries are given. `status=draft` asks for the drafts of a model that keeps them instead, and only a
 * caller that may preview gets them. A list leaves the entries out through StarDust's index of the status, and every
 * entry that comes back is checked against its own status in HyperCMS too, so an entry is given only when both agree.
 */
class Content extends ContentController
{
    public function index(string $reference = '')
    {
        return $this->read($reference, function (array $model, ContentRequest $request, array $indexed, ?FilterNode $scope): array {
            return service('entryStore')->fieldPage((int) $model['id'], $this->apiCaller()->hiddenIds(), $request->sort, $this->both($request->filter, $scope), $request->limit, $request->page, (int) config('HyperEngine')->filterCountLimit);
        }, false);
    }

    public function show(string $reference = '', string $id = '')
    {
        return $this->read($reference, function (array $model, ContentRequest $request, array $indexed, ?FilterNode $scope) use ($id): array {
            $row = ctype_digit($id) ? service('entryStore')->findRow($id) : null;
            if ($row === null || (int) $row['model_id'] !== (int) $model['id']) {
                return ['data' => [], 'total' => 0, 'more' => false];
            }

            return ['data' => [$row], 'total' => 1, 'more' => false];
        }, true);
    }

    public function slug(string $reference = '', string $slug = '')
    {
        return $this->read($reference, function (array $model, ContentRequest $request, array $indexed, ?FilterNode $scope) use ($slug): array {
            $field = (string) ($model['slug_field'] ?? '');
            if ($field === '') {
                throw new InvalidArgumentException(lang('Content.noSlugField'));
            }
            // A field that is a password now, or was one in an earlier saved version, still holds passwords, and finding an
            // entry by an exact match on it would tell a caller what they are.
            $modelId = (int) $model['id'];
            $secret  = [...SecretFields::ids((string) $model['fields']), ...(SecretFields::pastIds([$modelId])[$modelId] ?? [])];
            if (in_array($field, $secret, true)) {
                throw new InvalidArgumentException(lang('Content.noSlugField'));
            }
            $indexed = array_diff_key($indexed, array_flip($secret));
            if (! isset($indexed[$field])) {
                throw new InvalidArgumentException(lang('Content.slugNotIndexed'));
            }

            return service('entryStore')->fieldPage($modelId, $this->apiCaller()->hiddenIds(), null, $this->both(FieldFilters::parse([$field => $slug], $indexed), $scope), 1, 1, 1);
        }, true);
    }

    /**
     * The steps all three reads share. The callback finds the rows, and `$single` says the answer is one entry.
     *
     * @param callable(array<string, mixed>, ContentRequest, array<string, string>, FilterNode|null): array{data: list<array<string, mixed>>, total: int|null, more: bool} $find
     */
    private function read(string $reference, callable $find, bool $single): ResponseInterface
    {
        if ($denied = $this->guard()) {
            return $denied;
        }

        $model = $this->model($reference);
        if ($model === null) {
            return $this->deny(ResponseInterface::HTTP_NOT_FOUND, lang('Content.modelNotFound'));
        }

        $modelId    = (int) $model['id'];
        $definition = json_decode((string) $model['fields'], true);
        // A field the module that chose the model keeps for itself cannot be asked for, filtered on or sorted by.
        $private    = $this->privateFields($modelId);
        $definition = array_values(array_filter(is_array($definition) ? $definition : [], static fn (mixed $field): bool => ! is_array($field) || ! in_array($field['id'] ?? null, $private, true)));
        $earlier    = SecretFields::pastIds([$modelId])[$modelId] ?? [];
        $everything = service('entryStore')->indexedFields($modelId);

        // The status field is for this controller. A caller never sorts or filters on it.
        $indexed = array_diff_key($everything, [EntryStatus::FIELD => true], array_flip($private));

        // A single entry takes the parameters that shape it, and a list takes all of them.
        $query = $this->request->getGet() ?? [];
        if ($single) {
            $query = array_intersect_key($query, array_flip(['fields', 'populate', 'status']));
        }

        try {
            $request = ContentRequest::parse($query, $definition, $indexed, $earlier);
        } catch (InvalidArgumentException $e) {
            return $this->deny(ResponseInterface::HTTP_UNPROCESSABLE_ENTITY, $e->getMessage());
        }

        $preview = $request->status === EntryStatus::DRAFT;
        if ($preview && ! $this->apiCaller()->mayPreview()) {
            return $this->deny(ResponseInterface::HTTP_FORBIDDEN, lang('Content.draftNotAllowed'));
        }

        $etag = Delivery::etag($this->dependsOn(['model' => (new WriteVersions())->forModel($modelId)]));
        if ($unchanged = $this->unchanged($etag, $preview)) {
            return $unchanged;
        }

        $keeps = ! empty($model['has_drafts']);
        if (! $keeps && $preview) {
            // A model that keeps no drafts has none.
            $result = ['data' => [], 'total' => 0, 'more' => false];
        } else {
            try {
                $scope  = $keeps ? $this->statusScope($request->status, $everything) : null;
                $result = $find($model, $request, $indexed, $scope);
            } catch (RuntimeException $e) {
                return $this->deny(ResponseInterface::HTTP_SERVICE_UNAVAILABLE, $e->getMessage());
            } catch (ScanLimitExceeded | InvalidArgumentException $e) {
                return $this->deny(ResponseInterface::HTTP_UNPROCESSABLE_ENTITY, $e->getMessage());
            } catch (QueryFilterValidationException $e) {
                return $this->deny(ResponseInterface::HTTP_UNPROCESSABLE_ENTITY, lang('Filterable.filterRefused', ['reason' => $e->getMessage()]));
            } catch (Throwable $e) {
                // StarDust refuses a field that stopped being indexed between the check and the read.
                if (str_starts_with($e::class, 'StarDust\\Exception\\')) {
                    return $this->deny(ResponseInterface::HTTP_UNPROCESSABLE_ENTITY, lang('Filterable.filterRefused', ['reason' => $e->getMessage()]));
                }

                throw $e;
            }

            // The status in HyperCMS has the last word, so an entry whose two copies disagree is not given.
            $result['data'] = array_values(array_filter($result['data'], static fn (array $row): bool => ($row['status'] ?? EntryStatus::PUBLISHED) === $request->status || ! $keeps && $request->status === EntryStatus::PUBLISHED));
        }

        if ($single && $result['data'] === []) {
            return $this->deny(ResponseInterface::HTTP_NOT_FOUND, lang('Content.entryNotFound'));
        }

        $entries = $this->serializer()->serialize($result['data'], $request->fields, $request->populate);
        $handle  = (string) (($model['handle'] ?? '') !== '' ? $model['handle'] : $modelId);

        if ($single) {
            return $this->deliver(['data' => $entries[0], 'meta' => ['model' => $handle]], $etag, $preview);
        }

        $total = $result['total'];

        return $this->deliver([
            'data' => $entries,
            'meta' => [
                'model'       => $handle,
                'page'        => $request->page,
                'limit'       => $request->limit,
                'total'       => $total,
                'total_pages' => $total === null ? null : (int) ceil($total / $request->limit),
                'has_more'    => $result['more'],
            ],
        ], $etag, $preview);
    }

    /**
     * The filter that keeps a read to the entries of one status, for a model that keeps drafts.
     *
     * @param array<string, string> $indexed Every field StarDust indexes for the model, the status field included.
     *
     * @throws RuntimeException When the status is not indexed yet, which is while the model has just taken to drafts. A read
     *                          then would have to give every entry or none, so it gives none.
     */
    private function statusScope(string $status, array $indexed): FilterNode
    {
        if (! isset($indexed[EntryStatus::FIELD])) {
            throw new RuntimeException(lang('Content.statusNotReady'));
        }

        return FieldFilters::parse([EntryStatus::FIELD => $status], $indexed);
    }

    /**
     * Both filters, or the one there is.
     */
    private function both(?FilterNode $filter, ?FilterNode $scope): ?FilterNode
    {
        if ($filter === null || $scope === null) {
            return $filter ?? $scope;
        }

        return new AndNode([...($filter instanceof AndNode ? $filter->args : [$filter]), ...($scope instanceof AndNode ? $scope->args : [$scope])]);
    }

    private function serializer(): EntrySerializer
    {
        $caller = $this->apiCaller();

        return new EntrySerializer(
            static fn (array $ids): array => service('files')->findMany($ids),
            // A relation never fills in a draft, not even in a preview, since the draft belongs to another model's editors.
            static fn (array $ids): array => array_values(array_filter(
                service('entryStore')->recent(['ids' => $ids, 'hidden_model_ids' => $caller->hiddenIds()]),
                static fn (array $row): bool => ($row['status'] ?? EntryStatus::PUBLISHED) === EntryStatus::PUBLISHED,
            )),
            $this->modelsById(),
            null,
            fn (int $modelId): array => $this->privateFields($modelId),
        );
    }
}
