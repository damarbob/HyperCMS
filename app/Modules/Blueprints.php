<?php

namespace App\Modules;

use App\Data\ModelStore;
use App\Data\Abilities;
use InvalidArgumentException;
use LogicException;

/**
 * Finds the models that fit the blueprints of the modules and makes a model from a blueprint, so the screen of a module
 * can offer both and keep the choice.
 */
final class Blueprints
{
    public function __construct(private readonly ModelStore $models, private readonly Modules $modules)
    {
    }

    /**
     * The blueprint a module declared under a key.
     *
     * @throws InvalidArgumentException When the module has no such blueprint.
     */
    public function find(string $module, string $key): Blueprint
    {
        foreach ($this->modules->blueprints() as $entry) {
            if ($entry['module'] === $module && $entry['blueprint']->key === $key) {
                return $entry['blueprint'];
            }
        }

        throw new InvalidArgumentException("The module $module has no blueprint '$key'.");
    }

    /**
     * The live models whose fields fit a blueprint of a module. A relation to another blueprint of the module must point
     * to the model chosen for it, or to any model that fits it while none that fits is chosen.
     *
     * @return list<array{id: int, name: string}>
     *
     * @throws LogicException When blueprints relate to each other in a circle.
     */
    public function fitting(string $module, Blueprint $blueprint): array
    {
        return $this->among($this->models->allArray(), $module, $blueprint, []);
    }

    /**
     * The model of a blueprint. The one already chosen is kept, a model that fits is chosen next, and one is made only
     * when none fits.
     */
    public function ensure(string $module, Blueprint $blueprint, int $userId): int
    {
        $fitting = array_column($this->fitting($module, $blueprint), 'id');
        $current = $this->modules->modelOf($module, $blueprint->key);

        if ($current !== null && in_array($current, $fitting, true)) {
            return $current;
        }
        if ($fitting !== []) {
            $this->modules->useModel($module, $blueprint->key, $fitting[0]);

            return $fitting[0];
        }

        return $this->make($module, $blueprint, $userId);
    }

    /**
     * Make a model from a blueprint and keep it as the choice of the module. A blueprint it relates to gets its model
     * first. Roles that hold every action on models of the developers' kind get the same on this one, and a superadmin
     * has everything anyway.
     *
     * @param string|null $group The group the model is listed under, or null for the name of the blueprint.
     */
    public function make(string $module, Blueprint $blueprint, int $userId, ?string $group = null): int
    {
        $related = [];
        foreach (array_unique($blueprint->relations) as $key) {
            $related[$key] = $this->ensure($module, $this->find($module, $key), $userId);
        }

        // The handle the blueprint suggests is used when it is free, and the model gets one from its name otherwise.
        $handle = $blueprint->handle !== null && ! $this->models->handleTaken($blueprint->handle) ? $blueprint->handle : null;

        $id = $this->models->create([
            'name'        => $blueprint->label,
            'handle'      => $handle,
            'slug_field'  => $blueprint->slugField,
            'group'       => $group ?? $blueprint->label,
            'icon'        => $blueprint->icon,
            'fields'      => json_encode($blueprint->definitions($related), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'label_field' => $blueprint->labelField,
            'access'      => ['developer' => Abilities::MODEL_ACTIONS],
        ], $userId);

        $this->modules->useModel($module, $blueprint->key, $id);

        return $id;
    }

    /**
     * @param list<array<string, mixed>> $models The rows of the live models.
     * @param list<string>               $chain  The keys of the blueprints that led here.
     *
     * @return list<array{id: int, name: string}>
     */
    private function among(array $models, string $module, Blueprint $blueprint, array $chain): array
    {
        $chain[] = $blueprint->key;
        $targets = [];
        foreach (array_unique($blueprint->relations) as $key) {
            if (in_array($key, $chain, true)) {
                throw new LogicException("The blueprints of the module $module relate to each other in a circle at '$key'.");
            }

            $fitting       = array_column($this->among($models, $module, $this->find($module, $key), $chain), 'id');
            $chosen        = $this->modules->modelOf($module, $key);
            $targets[$key] = $chosen !== null && in_array($chosen, $fitting, true) ? [$chosen] : $fitting;
        }

        $found = [];
        foreach ($models as $model) {
            $fields = json_decode((string) ($model['fields'] ?? ''), true);
            if (is_array($fields) && $blueprint->fits($fields, $targets)) {
                $found[] = ['id' => (int) $model['id'], 'name' => (string) $model['name']];
            }
        }

        return $found;
    }
}
