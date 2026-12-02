<?php

namespace App\Modules;

use App\Fields\AbstractField;

/**
 * A model a module needs. The module states the fields it expects, in version 2, and the admin offers to make a model
 * from them or to pick an existing model that has them. The choice is kept in the settings under the name that `Modules::settingKey()` gives,
 * and the module reads the model id from `service('modules')->modelOf($module, $key)`, so no module scans the models.
 */
final class Blueprint
{
    /**
     * @param string                       $key         A name for the model inside the module, such as `page`.
     * @param list<array<string, mixed>>   $fields      The fields the model must have, as version 2 definitions.
     * @param string|null                  $labelField  The id of the field that names the entries.
     * @param string                       $icon        The icon of a model made from the blueprint.
     * @param array<string, list<string>>  $accepts     Other types a field may have and still fit, by field id. A model
     *                                                  that holds a link as text fits a blueprint that asks for a file.
     * @param list<string>                 $optional    The ids of fields a model may leave out. A model that has one must
     *                                                  still have it in the right type, and a new model gets them all.
     * @param array<string, string>        $relations   For a relation field, by field id, the key of the blueprint of the
     *                                                  same module whose model the field points to.
     * @param string|null                  $handle      The handle a model made from the blueprint gets when no model has it yet.
     * @param string|null                  $slugField   The field of a model made from the blueprint that its entries are found
     *                                                  by in the content API.
     * @param list<string>                 $private     The ids of fields the content API never gives, such as data only the
     *                                                  module's own editor reads. It holds for the model the module chose.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $description,
        public readonly array $fields,
        public readonly ?string $labelField = null,
        public readonly string $icon = 'doc',
        public readonly array $accepts = [],
        public readonly array $optional = [],
        public readonly array $relations = [],
        public readonly ?string $handle = null,
        public readonly ?string $slugField = null,
        public readonly array $private = [],
    ) {
    }

    /**
     * Whether a model has every field the blueprint asks for, apart from optional ones, with the same type or one it
     * accepts. A relation to another blueprint must point to one of that blueprint's models and hold as many entries.
     *
     * @param list<array<string, mixed>> $modelFields
     * @param array<string, list<int>>   $targets     By blueprint key, the ids of the models a relation may point to.
     */
    public function fits(array $modelFields, array $targets = []): bool
    {
        $byId = [];
        foreach ($modelFields as $field) {
            if (is_array($field) && is_string($field['id'] ?? null)) {
                $byId[$field['id']] = $field;
            }
        }

        foreach ($this->fields as $wanted) {
            $id   = (string) ($wanted['id'] ?? '');
            $have = $byId[$id] ?? null;
            if ($have === null) {
                if (in_array($id, $this->optional, true)) {
                    continue;
                }

                return false;
            }

            $type = $have['type'] ?? null;
            if (in_array($type, $this->accepts[$id] ?? [], true)) {
                continue;
            }
            if ($type !== ($wanted['type'] ?? null)) {
                return false;
            }

            $sibling = $this->relations[$id] ?? null;
            if ($sibling !== null && (
                ! in_array((int) ($have['model'] ?? 0), $targets[$sibling] ?? [], true)
                || AbstractField::flag($have['multiple'] ?? false) !== AbstractField::flag($wanted['multiple'] ?? false)
            )) {
                return false;
            }
        }

        return true;
    }

    /**
     * The fields of a new model, with each relation to another blueprint pointed at that blueprint's model.
     *
     * @param array<string, int> $models By blueprint key, the model of every blueprint the relations name.
     *
     * @return list<array<string, mixed>>
     */
    public function definitions(array $models): array
    {
        return array_map(function (array $field) use ($models): array {
            $sibling = $this->relations[$field['id'] ?? ''] ?? null;

            return $sibling === null ? $field : [...$field, 'model' => $models[$sibling]];
        }, $this->fields);
    }
}
