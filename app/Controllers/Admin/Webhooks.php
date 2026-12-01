<?php

namespace App\Controllers\Admin;

use App\Controllers\AdminController;
use App\Data\Webhooks\Dispatcher;
use App\Data\Webhooks\Events;
use App\Data\Webhooks\Webhooks as Store;
use App\Fields\FieldTypes;
use InvalidArgumentException;

/**
 * The webhooks, for the people who may manage them: the list, a form to make one, buttons to test, pause and delete one, and
 * the log of the latest deliveries. The secret of a webhook is shown once, right after it is made.
 */
class Webhooks extends AdminController
{
    public function index()
    {
        return $this->page(['name' => '', 'url' => '', 'all' => true, 'events' => []], '', 200);
    }

    public function create()
    {
        $post   = $this->request->getPost();
        $name   = trim((string) (is_string($post['name'] ?? null) ? $post['name'] : ''));
        $url    = trim((string) (is_string($post['url'] ?? null) ? $post['url'] : ''));
        $all    = ! empty($post['all_events']);
        $events = array_values(array_filter(is_array($post['events'] ?? null) ? $post['events'] : [], [Events::class, 'isValid']));

        try {
            $made = (new Store())->create($name, $url, $all ? null : $events, (int) auth()->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->page(['name' => $name, 'url' => $url, 'all' => $all, 'events' => $events], $e->getMessage(), 422);
        }

        // The secret is shown from this one flash and nowhere else.
        session()->setFlashdata('new_webhook', ['name' => $name, 'secret' => $made['secret']]);

        return $this->back();
    }

    public function test($id)
    {
        $webhook = is_numeric($id) ? (new Store())->find((int) $id) : null;
        if ($webhook === null) {
            return $this->back()->with('error', lang('Webhooks.notFound'));
        }

        try {
            $delivery = (new Dispatcher())->ping((int) $id);
        } catch (InvalidArgumentException $e) {
            return $this->back()->with('error', $e->getMessage());
        }

        $message = lang('Webhooks.tested', ['name' => (string) $webhook['name'], 'status' => lang('Webhooks.status_' . $delivery['status'])]);
        if ($delivery['status'] === 'delivered') {
            return $this->back()->with('success', $message);
        }

        return $this->back()->with('error', trim($message . ' ' . $delivery['error']));
    }

    public function pause($id)
    {
        return $this->setActive($id, false, 'paused');
    }

    public function resume($id)
    {
        return $this->setActive($id, true, 'resumed');
    }

    public function delete($id)
    {
        $done = is_numeric($id) && (new Store())->delete((int) $id);

        return $this->back()->with($done ? 'success' : 'error', lang($done ? 'Webhooks.deleted' : 'Webhooks.notFound'));
    }

    private function setActive($id, bool $active, string $said)
    {
        $store = new Store();
        if (! is_numeric($id) || $store->find((int) $id) === null) {
            return $this->back()->with('error', lang('Webhooks.notFound'));
        }
        $store->setActive((int) $id, $active);

        return $this->back()->with('success', lang('Webhooks.' . $said));
    }

    private function back()
    {
        return redirect()->to(base_url('admin/webhooks'));
    }

    /**
     * @param array{name: string, url: string, all: bool, events: list<string>} $values
     */
    private function page(array $values, string $error, int $status)
    {
        $types = FieldTypes::core();
        $when  = static fn (?string $value): string => $value === null || $value === '' ? '<span class="muted">' . esc(lang('Webhooks.never')) . '</span>' : $types->get('datetime')->cell($value, ['id' => 'x', 'type' => 'datetime']);
        $label = static fn (string $event): string => lang('Webhooks.event_' . str_replace('.', '_', $event));
        $form  = static fn (int $id, string $action, string $text, string $confirm = ''): string => '<form method="post" action="' . attr(base_url('admin/webhooks/' . $id . '/' . $action)) . '"'
            . ($confirm === '' ? '' : ' onsubmit="return confirm(' . attr(json_encode($confirm, JSON_UNESCAPED_UNICODE)) . ')"') . '>'
            . csrf_field() . ui('button', ['label' => $text, 'type' => 'submit', 'variant' => 'quiet', 'size' => 'small']) . '</form>';

        $store = new Store();
        $log   = $store->recent();

        $rows = [];
        foreach ($store->all() as $webhook) {
            $id     = (int) $webhook['id'];
            $active = ! empty($webhook['active']);
            $listed = $webhook['events'] === null || $webhook['events'] === '' ? null : json_decode((string) $webhook['events'], true);
            $events = $listed === null
                ? '<span class="chip tint">' . esc(lang('Webhooks.everyEvent')) . '</span>'
                : '<div class="chips">' . implode('', array_map(static fn ($e): string => '<span class="chip">' . esc((string) $e) . '</span>', is_array($listed) ? $listed : [])) . '</div>';
            $latest = $store->recent(1, $id)[0] ?? null;

            $rows[] = [
                'id'      => $id,
                'label'   => (string) $webhook['name'],
                'cells'   => [
                    'name'   => '<strong>' . esc((string) $webhook['name']) . '</strong><br><code style="overflow-wrap: anywhere">' . esc((string) $webhook['url']) . '</code>',
                    'events' => $events,
                    'state'  => '<span class="chip' . ($active ? ' ok' : '') . '">' . esc(lang($active ? 'Webhooks.stateActive' : 'Webhooks.statePaused')) . '</span>',
                    'last'   => $latest === null ? $when(null) : $this->statusChip((string) $latest['status']) . '<br>' . $when((string) $latest['created_at']),
                ],
                'actions' => ($active ? $form($id, 'test', lang('Webhooks.test')) . $form($id, 'pause', lang('Webhooks.pause')) : $form($id, 'resume', lang('Webhooks.resume')))
                    . $form($id, 'delete', lang('Webhooks.delete'), lang('Webhooks.confirmDelete')),
            ];
        }

        $deliveries = [];
        foreach ($log as $delivery) {
            $result = trim(($delivery['response_status'] !== null ? (int) $delivery['response_status'] . ' ' : '') . (string) $delivery['error']);

            $deliveries[] = [
                'id'    => (int) $delivery['id'],
                'label' => (string) $delivery['event'],
                'cells' => [
                    'event'    => esc($label((string) $delivery['event'])) . '<br><code>' . esc((string) $delivery['event']) . '</code>',
                    'webhook'  => esc((string) $delivery['webhook']),
                    'status'   => $this->statusChip((string) $delivery['status']),
                    'attempts' => (string) (int) $delivery['attempts'],
                    'result'   => esc($result),
                    'when'     => $when((string) $delivery['created_at']),
                ],
            ];
        }

        $this->data = array_merge($this->data, [
            'title'      => lang('Webhooks.title'),
            'crumbs'     => [[lang('Webhooks.title'), null]],
            'columns'    => [
                ['key' => 'name', 'label' => lang('Webhooks.name'), 'class' => 'label-cell'],
                ['key' => 'events', 'label' => lang('Webhooks.events')],
                ['key' => 'state', 'label' => lang('Webhooks.state')],
                ['key' => 'last', 'label' => lang('Webhooks.lastDelivery')],
            ],
            'rows'       => $rows,
            'logColumns' => [
                ['key' => 'event', 'label' => lang('Webhooks.colEvent'), 'class' => 'label-cell'],
                ['key' => 'webhook', 'label' => lang('Webhooks.colWebhook')],
                ['key' => 'status', 'label' => lang('Webhooks.colStatus')],
                ['key' => 'attempts', 'label' => lang('Webhooks.colAttempts')],
                ['key' => 'result', 'label' => lang('Webhooks.colResult')],
                ['key' => 'when', 'label' => lang('Webhooks.colWhen')],
            ],
            'deliveries' => $deliveries,
            'values'     => $values,
            'error'      => $error,
            'choices'    => array_combine(Events::ALL, array_map($label, Events::ALL)),
            'newWebhook' => session()->getFlashdata('new_webhook'),
        ]);

        return $this->response->setStatusCode($status)->setBody(view('admin/webhooks', $this->data));
    }

    private function statusChip(string $status): string
    {
        $tone = ['delivered' => ' ok', 'failed' => ' bad'][$status] ?? '';

        return '<span class="chip' . $tone . '">' . esc(lang('Webhooks.status_' . $status)) . '</span>';
    }
}
