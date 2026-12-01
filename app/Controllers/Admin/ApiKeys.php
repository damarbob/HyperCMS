<?php

namespace App\Controllers\Admin;

use App\Controllers\AdminController;
use App\Data\ApiKeys as Keys;
use App\Data\Permissions;
use App\Fields\FieldTypes;
use CodeIgniter\I18n\Time;
use InvalidArgumentException;

/**
 * The delivery keys of the content API, for the people who may manage them: the list, a form to make one, and a button
 * to revoke one. A key is shown once, right after it is made, because only its hash is kept.
 *
 * A key may name only models that the person making it may read themselves, so making a key never widens what anyone
 * can read. A key for every model also reads the models made later, which nobody can vouch for in advance, so only a
 * superadmin may make one.
 */
class ApiKeys extends AdminController
{
    public function index()
    {
        return $this->page(['name' => '', 'models' => [], 'all' => false, 'scopes' => ['content.read'], 'expires' => ''], '', 200);
    }

    public function create()
    {
        $post   = $this->request->getPost();
        $name   = trim((string) ($post['name'] ?? ''));
        $asked  = is_array($post['scopes'] ?? null) ? array_map('strval', $post['scopes']) : [];
        $scopes = Keys::scopes($asked);
        $all    = ! empty($post['all_models']);
        $models = array_values(array_unique(array_map('intval', is_array($post['models'] ?? null) ? $post['models'] : [])));
        $date   = trim((string) ($post['expires'] ?? ''));

        $values = ['name' => $name, 'models' => $models, 'all' => $all, 'scopes' => $scopes, 'expires' => $date];

        $readable = array_keys($this->readableModels());
        $everyone = $this->mayPickAll();
        $problem  = '';
        if ($name === '' || mb_strlen($name) > 100) {
            $problem = lang('ApiKeys.nameInvalid');
        } elseif ($scopes === []) {
            $problem = lang('ApiKeys.scopesRequired');
        } elseif ($all && ! $everyone) {
            $problem = lang('ApiKeys.allNotAllowed');
        } elseif (! $all && $models === []) {
            $problem = lang('ApiKeys.modelsRequired');
        } elseif (! $all && array_diff($models, $readable) !== []) {
            $problem = lang('ApiKeys.modelNotAllowed');
        }

        $expires = null;
        if ($problem === '' && $date !== '') {
            $time = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? Time::createFromFormat('Y-m-d H:i:s', $date . ' 23:59:59') : false;
            if ($time === false || ! Time::now()->isBefore($time)) {
                $problem = lang('ApiKeys.expiresInvalid');
            } else {
                $expires = $time->format('Y-m-d H:i:s');
            }
        }

        if ($problem !== '') {
            return $this->page($values, $problem, 422);
        }

        try {
            $made = service('apiKeys')->create($name, $all ? null : $models, $scopes, $expires, (int) auth()->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->page($values, $e->getMessage(), 422);
        }

        // The key is in this one flash and nowhere else.
        session()->setFlashdata('new_key', ['name' => $name, 'key' => $made['key']]);

        return redirect()->to(base_url('admin/api-keys'));
    }

    public function revoke($id)
    {
        $done = is_numeric($id) && service('apiKeys')->revoke((int) $id);

        return redirect()->to(base_url('admin/api-keys'))->with($done ? 'success' : 'error', lang($done ? 'ApiKeys.revoked' : 'ApiKeys.notFound'));
    }

    /**
     * The live models the signed-in person may read, by id.
     *
     * @return array<int, string>
     */
    private function readableModels(): array
    {
        $access = service('modelAccess');
        $user   = auth()->user();
        $found  = [];
        foreach (service('modelStore')->allArray() as $model) {
            if ($access->canRead($user, (int) $model['id'])) {
                $found[(int) $model['id']] = (string) $model['name'];
            }
        }

        return $found;
    }

    /**
     * Whether the person may make a key for every model, which is only a superadmin, who reads every model now and later.
     */
    private function mayPickAll(): bool
    {
        return service('permissions')->mayAssignRole(auth()->user(), Permissions::SUPERADMIN);
    }

    /**
     * @param array{name: string, models: list<int>, all: bool, scopes: list<string>, expires: string} $values
     */
    private function page(array $values, string $error, int $status)
    {
        $types  = FieldTypes::core();
        $when   = static fn (?string $value): string => $value === null || $value === '' ? '<span class="muted">' . esc(lang('ApiKeys.never')) . '</span>' : $types->get('datetime')->cell($value, ['id' => 'x', 'type' => 'datetime']);
        $names  = [];
        foreach (service('modelStore')->allArray() as $model) {
            $names[(int) $model['id']] = (string) $model['name'];
        }

        $rows = [];
        foreach (service('apiKeys')->all() as $key) {
            $state   = Keys::state($key);
            $listed  = $key['model_ids'] === null || $key['model_ids'] === '' ? null : json_decode((string) $key['model_ids'], true);
            $models  = $listed === null
                ? '<span class="chip tint">' . esc(lang('ApiKeys.everyModel')) . '</span>'
                : '<div class="chips">' . implode('', array_map(static fn ($id): string => '<span class="chip">' . esc($names[(int) $id] ?? ('#' . (int) $id)) . '</span>', is_array($listed) ? $listed : [])) . '</div>';
            $scopes  = json_decode((string) $key['scopes'], true);

            $rows[] = [
                'id'      => (int) $key['id'],
                'label'   => (string) $key['name'],
                'cells'   => [
                    'name'    => '<strong>' . esc((string) $key['name']) . '</strong><br><code>' . esc((string) $key['prefix']) . '...</code>',
                    'models'  => $models,
                    'scopes'  => '<div class="chips">' . implode('', array_map(static fn ($s): string => '<span class="chip">' . esc((string) $s) . '</span>', is_array($scopes) ? $scopes : [])) . '</div>',
                    'state'   => '<span class="chip ' . ($state === 'ok' ? 'ok' : 'bad') . '">' . esc(lang('ApiKeys.state_' . $state)) . '</span>',
                    'used'    => $when($key['last_used_at'] !== null ? (string) $key['last_used_at'] : null),
                    'expires' => $when($key['expires_at'] !== null ? (string) $key['expires_at'] : null),
                ],
                'actions' => $state === 'revoked' ? '' : '<form method="post" action="' . attr(base_url('admin/api-keys/' . (int) $key['id'] . '/revoke')) . '" onsubmit="return confirm(' . attr(json_encode(lang('ApiKeys.confirmRevoke'), JSON_UNESCAPED_UNICODE)) . ')">' . csrf_field() . ui('button', ['label' => lang('ApiKeys.revoke'), 'type' => 'submit', 'variant' => 'quiet', 'size' => 'small']) . '</form>',
            ];
        }

        $this->data = array_merge($this->data, [
            'title'    => lang('ApiKeys.title'),
            'crumbs'   => [[lang('ApiKeys.title'), null]],
            'columns'  => [
                ['key' => 'name', 'label' => lang('ApiKeys.name'), 'class' => 'label-cell'],
                ['key' => 'models', 'label' => lang('ApiKeys.models')],
                ['key' => 'scopes', 'label' => lang('ApiKeys.scopes')],
                ['key' => 'state', 'label' => lang('ApiKeys.state')],
                ['key' => 'used', 'label' => lang('ApiKeys.lastUsed')],
                ['key' => 'expires', 'label' => lang('ApiKeys.expires')],
            ],
            'rows'     => $rows,
            'values'   => $values,
            'error'    => $error,
            'choices'  => $this->readableModels(),
            'mayAll'   => $this->mayPickAll(),
            'scopes'   => Keys::SCOPES,
            'newKey'   => session()->getFlashdata('new_key'),
        ]);

        return $this->response->setStatusCode($status)->setBody(view('admin/api_keys', $this->data));
    }
}
