<?php

namespace App\Controllers\API\v1;

use App\Data\Content\ContentRequest;
use App\Data\Content\Delivery;
use App\Data\Content\EntrySerializer;
use App\Data\Entries\FieldFilters;
use App\Data\Entries\ScanLimitExceeded;
use App\Data\Entries\SecretFields;
use App\Data\WriteVersions;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use StarDust\Filter\QueryFilterValidationException;
use Throwable;

/**
 * The entries of a model for a website or an app, as typed JSON.
 *
 * `GET content/{model}` lists, `GET content/{model}/{id}` gives one entry and `GET content/{model}/slug/{slug}` finds one
 * by the slug field of its model. `{model}` is the handle of the model or its id. A caller sees only the models it may
 * read, and a model it may not read is answered like one that does not exist. See `ContentRequest` for the query string.
 */
class Content extends ContentController
{
    public function index(string $reference = '')
    {
        return $this->read($reference, function (array $model, ContentRequest $request, array $indexed): array {
            if ($request->status === 'draft') {
                // Entries have no status yet, so none is a draft.
                return ['data' => [], 'total' => 0, 'more' => false];
            }

            return service('entryStore')->fieldPage((int) $model['id'], $this->apiCaller()->hiddenIds(), $request->sort, $request->filter, $request->limit, $request->page, (int) config('HyperEngine')->filterCountLimit);
        }, false);
    }

    public function show(string $reference = '', string $id = '')
    {
        return $this->read($reference, function (array $model, ContentRequest $request, array $indexed) use ($id): array {
            $row = ctype_digit($id) ? service('entryStore')->findRow($id) : null;
            if ($row === null || (int) $row['model_id'] !== (int) $model['id'] || $request->status === 'draft') {
                return ['data' => [], 'total' => 0, 'more' => false];
            }

            return ['data' => [$row], 'total' => 1, 'more' => false];
        }, true);
    }

    public function slug(string $reference = '', string $slug = '')
    {
        return $this->read($reference, function (array $model, ContentRequest $request, array $indexed) use ($slug): array {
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
            if ($request->status === 'draft') {
                return ['data' => [], 'total' => 0, 'more' => false];
            }

            return service('entryStore')->fieldPage((int) $model['id'], $this->apiCaller()->hiddenIds(), null, FieldFilters::parse([$field => $slug], $indexed), 1, 1, 1);
        }, true);
    }

    /**
     * The steps all three reads share. The callback finds the rows, and `$single` says the answer is one entry.
     *
     * @param callable(array<string, mixed>, ContentRequest, array<string, string>): array{data: list<array<string, mixed>>, total: int|null, more: bool} $find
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
        $definition = is_array($definition) ? $definition : [];
        $earlier    = SecretFields::pastIds([$modelId])[$modelId] ?? [];
        $indexed    = service('entryStore')->indexedFields($modelId);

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

        $preview = $request->status === 'draft';
        if ($preview && ! $this->apiCaller()->mayPreview()) {
            return $this->deny(ResponseInterface::HTTP_FORBIDDEN, lang('Content.draftNotAllowed'));
        }

        $etag = Delivery::etag($this->dependsOn(['model' => (new WriteVersions())->forModel($modelId)]));
        if ($unchanged = $this->unchanged($etag, $preview)) {
            return $unchanged;
        }

        try {
            $result = $find($model, $request, $indexed);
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

    private function serializer(): EntrySerializer
    {
        $caller = $this->apiCaller();

        return new EntrySerializer(
            static fn (array $ids): array => service('files')->findMany($ids),
            static fn (array $ids): array => service('entryStore')->recent(['ids' => $ids, 'hidden_model_ids' => $caller->hiddenIds()]),
            $this->modelsById(),
        );
    }
}
