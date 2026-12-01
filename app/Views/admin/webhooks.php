<?php
/**
 * The webhooks and the log of their deliveries.
 *
 * @var list<array<string, mixed>>                                          $columns
 * @var list<array<string, mixed>>                                          $rows
 * @var list<array<string, mixed>>                                          $logColumns
 * @var list<array<string, mixed>>                                          $deliveries
 * @var array{name: string, url: string, all: bool, events: list<string>}   $values
 * @var string                                                              $error
 * @var array<string, string>                                               $choices    The words of every event, by its name.
 * @var array<string, string>|null                                          $newWebhook
 */
?>
<?= $this->extend('admin/layout/app') ?>

<?= $this->section('content') ?>
<div class="page-head">
    <div>
        <h1><?= esc(lang('Webhooks.title')) ?></h1>
        <p><?= esc(lang('Webhooks.text')) ?></p>
    </div>
</div>

<?php if (is_array($newWebhook)) : ?>
    <div class="alert ok" role="status">
        <?= icon('key') ?>
        <div class="stack" style="gap: var(--s2); min-width: 0">
            <strong><?= esc(lang('Webhooks.created', ['name' => $newWebhook['name']])) ?></strong>
            <span><?= esc(lang('Webhooks.copyNow')) ?></span>
            <code class="token-value" tabindex="0"><?= esc($newWebhook['secret']) ?></code>
            <span class="muted"><?= esc(lang('Webhooks.secretNote')) ?></span>
        </div>
    </div>
<?php endif ?>

<?php if ($rows === []) : ?>
    <div class="panel"><?= ui('emptyState', ['icon' => 'bolt', 'title' => lang('Webhooks.noneTitle'), 'text' => lang('Webhooks.noneText')]) ?></div>
<?php else : ?>
    <?= ui('table', ['caption' => lang('Webhooks.title'), 'columns' => $columns, 'rows' => $rows]) ?>
<?php endif ?>

<section class="panel" aria-labelledby="webhook-new" style="margin-top: var(--s5); max-width: 760px">
    <header><h2 id="webhook-new"><?= esc(lang('Webhooks.newTitle')) ?></h2></header>
    <form class="body stack" method="post" action="<?= attr(base_url('admin/webhooks')) ?>" x-data="{ all: <?= $values['all'] ? 'true' : 'false' ?> }">
        <?= csrf_field() ?>
        <?php if ($error !== '') : ?><div class="alert" role="alert"><?= icon('alert') ?><span><?= esc($error) ?></span></div><?php endif ?>
        <div class="field">
            <label for="w-name"><?= esc(lang('Webhooks.name')) ?><span class="req" aria-hidden="true">*</span></label>
            <input id="w-name" class="input" type="text" name="name" value="<?= attr($values['name']) ?>" required maxlength="100" autocomplete="off" aria-describedby="w-name-help">
            <p class="help" id="w-name-help"><?= esc(lang('Webhooks.nameHelp')) ?></p>
        </div>
        <div class="field">
            <label for="w-url"><?= esc(lang('Webhooks.url')) ?><span class="req" aria-hidden="true">*</span></label>
            <input id="w-url" class="input" type="url" name="url" value="<?= attr($values['url']) ?>" required maxlength="500" autocomplete="off" aria-describedby="w-url-help">
            <p class="help" id="w-url-help"><?= esc(lang('Webhooks.urlHelp')) ?></p>
        </div>
        <fieldset class="field" style="border: 0; padding: 0; margin: 0">
            <legend><?= esc(lang('Webhooks.events')) ?></legend>
            <div class="options">
                <label class="check"><input type="checkbox" name="all_events" value="1" x-model="all"<?= $values['all'] ? ' checked' : '' ?>> <span><?= esc(lang('Webhooks.everyEvent')) ?></span></label>
                <?php foreach ($choices as $event => $words) : ?>
                    <label class="check"><input type="checkbox" name="events[]" value="<?= attr($event) ?>" :disabled="all"<?= in_array($event, $values['events'], true) ? ' checked' : '' ?>> <span><?= esc($words) ?> <code><?= esc($event) ?></code></span></label>
                <?php endforeach ?>
            </div>
            <p class="help"><?= esc(lang('Webhooks.eventsHelp')) ?></p>
        </fieldset>
        <div><?= ui('button', ['label' => lang('Webhooks.create'), 'type' => 'submit', 'variant' => 'primary', 'icon' => 'plus']) ?></div>
    </form>
</section>

<section aria-labelledby="webhook-log" style="margin-top: var(--s5)">
    <h2 id="webhook-log"><?= esc(lang('Webhooks.logTitle')) ?></h2>
    <?php if ($deliveries === []) : ?>
        <p class="muted"><?= esc(lang('Webhooks.logEmpty')) ?></p>
    <?php else : ?>
        <?= ui('table', ['caption' => lang('Webhooks.logTitle'), 'columns' => $logColumns, 'rows' => $deliveries]) ?>
    <?php endif ?>
</section>
<?= $this->endSection() ?>
