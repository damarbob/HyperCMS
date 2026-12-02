<?php

namespace App\Controllers\API\v1;

use App\Data\Content\Delivery;
use App\Data\Entries\SecretFields;
use App\Fields\AbstractField;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * The models a caller may read and the fields each one has, so a site or an app can draw its types and build its queries
 * without the admin. `GET schema` lists the models and `GET schema/{model}` gives one, by handle or by id.
 *
 * A password field is not described, and neither is a field that was a password in an earlier saved version.
 */
class Schema extends ContentController
{
    public function index()
    {
        if ($denied = $this->guard()) {
            return $denied;
        }

        $etag = Delivery::etag($this->dependsOn());
        if ($unchanged = $this->unchanged($etag, false)) {
            return $unchanged;
        }

        $models = [];
        foreach ($this->modelsById() as $id => $row) {
            if ($this->apiCaller()->canRead($id)) {
                $models[] = $this->describe($row);
            }
        }

        return $this->deliver(['data' => $models, 'meta' => ['count' => count($models)]], $etag, false);
    }

    public function show(string $reference = '')
    {
        if ($denied = $this->guard()) {
            return $denied;
        }

        $model = $this->model($reference);
        if ($model === null) {
            return $this->deny(ResponseInterface::HTTP_NOT_FOUND, lang('Content.modelNotFound'));
        }

        $etag = Delivery::etag($this->dependsOn());
        if ($unchanged = $this->unchanged($etag, false)) {
            return $unchanged;
        }

        return $this->deliver(['data' => $this->describe($model), 'meta' => (object) []], $etag, false);
    }

    /**
     * @param array<string, mixed> $model
     *
     * @return array<string, mixed>
     */
    private function describe(array $model): array
    {
        $id         = (int) $model['id'];
        $definition = json_decode((string) $model['fields'], true);
        $secret     = [...SecretFields::ids((string) $model['fields']), ...(SecretFields::pastIds([$id])[$id] ?? [])];
        $indexed    = service('entryStore')->indexedFields($id);
        $handles    = $this->modelsById();
        $private    = $this->privateFields($id);

        $fields = [];
        foreach (is_array($definition) ? $definition : [] as $field) {
            if (! is_array($field) || ! is_string($field['id'] ?? null) || SecretFields::is($field) || in_array($field['id'], $private, true)) {
                continue;
            }

            $type = (string) ($field['type'] ?? '');
            $out  = [
                'id'         => $field['id'],
                'label'      => (string) ($field['label'] ?? $field['id']),
                'type'       => $type,
                'required'   => AbstractField::flag($field['required'] ?? false),
                'multiple'   => AbstractField::flag($field['multiple'] ?? false),
                'filterable' => isset($indexed[$field['id']]) && ! in_array($field['id'], $secret, true),
            ];

            if ($type === 'choice') {
                $out['choices'] = array_values(array_map(static fn ($choice): array => ['value' => $choice['value'] ?? null, 'label' => (string) ($choice['label'] ?? $choice['value'] ?? '')], array_filter((array) ($field['choices'] ?? []), 'is_array')));
            }
            if ($type === 'relation') {
                $target        = (int) ($field['model'] ?? 0);
                $out['target'] = isset($handles[$target]) && $this->apiCaller()->canRead($target) ? ((string) ($handles[$target]['handle'] ?? '') !== '' ? $handles[$target]['handle'] : (string) $target) : null;
            }

            $fields[] = $out;
        }

        return [
            'id'          => $id,
            'handle'      => ($model['handle'] ?? '') !== '' ? (string) $model['handle'] : null,
            'name'        => (string) $model['name'],
            'label_field' => ($model['label_field'] ?? '') !== '' ? (string) $model['label_field'] : null,
            'drafts'      => ! empty($model['has_drafts']),
            'slug_field'  => ($model['slug_field'] ?? '') !== '' && ! in_array($model['slug_field'], $secret, true) ? (string) $model['slug_field'] : null,
            'fields'      => $fields,
        ];
    }
}
