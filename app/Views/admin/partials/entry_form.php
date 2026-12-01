<?php
/**
 * The whole entry screen below the top bar: the title, the form, the details beside it and the bar that offers to save.
 * A save swaps this part, so the title and the details show the new version and an error shows under its field.
 *
 * @var string                    $heading     The title of the screen.
 * @var array<string, mixed>      $model
 * @var array<string, mixed>|null $entry
 * @var string                    $mode        `new` or `edit`
 * @var array<string, mixed>      $values
 * @var array<string, string>     $errors
 * @var list<array<string, mixed>> $definitions
 * @var App\Fields\FieldTypes     $types
 * @var array<string, bool>       $can
 * @var string                    $toolbar     HTML that modules add beside the save button.
 * @var bool                      $conflict    Whether the save was refused because a newer version is live.
 * @var int                       $copyOf      The entry that a new one is a copy of, or 0.
 */

$isNew    = $mode === 'new';
$entryId  = (int) ($entry['id'] ?? 0);
$labelKey = $model['label_field'] ?? null;
$subtitle = '';
if (! $isNew) {
    $label    = is_string($labelKey) && is_scalar($values[$labelKey] ?? null) && (string) $values[$labelKey] !== '' ? (string) $values[$labelKey] : '#' . $entryId;
    $subtitle = $label;
}
// A model that keeps drafts saves with a status. A new entry is published or kept as a draft, a published one is saved as it is or
// taken back to a draft, and a draft is saved as a draft or published.
$drafts = ! empty($model['has_drafts']);
$status = $isNew ? '' : (string) ($entry['status'] ?? 'published');
$stamp = static fn (?string $value): string => $value === null || $value === '' ? '' : $types->get('datetime')->cell($value, ['id' => 'x', 'type' => 'datetime']);
?>
<div id="entry" class="stack" style="gap: var(--s5)">
    <div class="page-head">
        <div>
            <h1><?= esc($heading) ?></h1>
            <?php if ($subtitle !== '') : ?><p><?= esc($subtitle) ?><?= ! empty($entry['edited_by']) ? ' · ' . esc(lang('Entries.by', ['name' => (string) $entry['edited_by']])) : '' ?></p><?php endif ?>
        </div>
        <div class="actions">
            <?= $toolbar ?>
            <?php if (! $isNew && $can['history']) : ?><?= ui('button', ['label' => lang('Entries.history'), 'href' => base_url('admin/model/' . (int) $model['id'] . '/' . $entryId . '/history'), 'icon' => 'history']) ?><?php endif ?>
            <?php if (! $isNew && $can['create']) : ?><?= ui('button', ['label' => lang('Entries.duplicate'), 'href' => base_url('admin/model/' . (int) $model['id'] . '/' . $entryId . '/duplicate'), 'icon' => 'copy']) ?><?php endif ?>
            <?php if ($isNew && $can['update']) : ?><?= ui('button', ['label' => lang('Entries.createAnother'), 'type' => 'submit', 'attrs' => ['form' => 'entry-form', 'name' => 'then', 'value' => 'new']]) ?><?php endif ?>
            <?php if ($can['update'] && $drafts) : ?>
                <?php if ($status === 'published') : ?>
                    <?= ui('button', ['label' => lang('Entries.unpublish'), 'type' => 'submit', 'attrs' => ['form' => 'entry-form', 'name' => 'status', 'value' => 'draft']]) ?>
                    <?= ui('button', ['label' => lang('Entries.save'), 'type' => 'submit', 'variant' => 'primary', 'attrs' => ['form' => 'entry-form', 'name' => 'status', 'value' => 'published']]) ?>
                <?php else : ?>
                    <?= ui('button', ['label' => lang('Entries.saveDraft'), 'type' => 'submit', 'attrs' => ['form' => 'entry-form', 'name' => 'status', 'value' => 'draft']]) ?>
                    <?= ui('button', ['label' => lang('Entries.publish'), 'type' => 'submit', 'variant' => 'primary', 'attrs' => ['form' => 'entry-form', 'name' => 'status', 'value' => 'published']]) ?>
                <?php endif ?>
            <?php elseif ($can['update']) : ?><?= ui('button', ['label' => $isNew ? lang('Entries.create') : lang('Entries.save'), 'type' => 'submit', 'variant' => 'primary', 'attrs' => ['form' => 'entry-form']]) ?><?php endif ?>
        </div>
    </div>

    <div class="form-grid">
        <form id="entry-form" method="post" action="<?= attr($formUrl) ?>" novalidate class="fields"
            x-data="{ dirty: <?= $errors !== [] || $message !== '' ? 'true' : 'false' ?> }" @input="dirty = true" @change="dirty = true"
            <?php if ($can['update']) : ?>hx-post="<?= attr($formUrl) ?>" hx-target="#entry" hx-swap="outerHTML" hx-disabled-elt="find button[type=submit]"<?php endif ?>>
            <?= csrf_field() ?>
            <?php if (! $isNew) : ?><input type="hidden" name="revision" value="<?= (int) ($entry['data_id'] ?? 0) ?>"><?php endif ?>
            <?php if ($isNew && $copyOf > 0) : ?><input type="hidden" name="copy_of" value="<?= (int) $copyOf ?>"><?php endif ?>

            <?php if ($message !== '') : ?>
                <div class="alert" role="alert">
                    <?= icon('alert') ?>
                    <span>
                        <?= esc($message) ?>
                        <?php if ($conflict) : ?><a href="<?= attr($formUrl . '/edit') ?>" target="_blank" rel="noopener"><?= esc(lang('Entries.openTheirs')) ?></a><?php endif ?>
                    </span>
                </div>
            <?php endif ?>

            <?php if ($definitions === []) : ?>
                <div class="panel"><?= ui('emptyState', ['title' => lang('Entries.noFields'), 'icon' => 'models']) ?></div>
            <?php endif ?>

            <?php // A disabled fieldset turns off every control inside it, for a person who may only read the entry. ?>
            <?php if (! $can['update']) : ?>
                <p class="muted" role="note"><?= esc(lang('Entries.readOnly')) ?></p>
                <fieldset disabled class="fields fields-readonly">
            <?php endif ?>
            <?php foreach ($definitions as $field) : ?>
                <?php $type = $types->get((string) ($field['type'] ?? '')); ?>
                <?php if ($type !== null) : ?><?= $type->input($values[$field['id']] ?? null, $field, $errors[$field['id']] ?? null) ?><?php endif ?>
            <?php endforeach ?>
            <?php if (! $can['update']) : ?></fieldset><?php endif ?>

            <?php if ($can['update'] && $definitions !== []) : ?>
                <div class="float-bar" x-show="dirty" x-cloak role="region" aria-label="<?= attr(lang('Entries.save')) ?>">
                    <span class="state"><span class="dot"></span><?= esc(lang('Entries.unsaved')) ?></span>
                    <?php if ($errors !== []) : ?><span class="muted"><?= esc(lang('Entries.needsAttention', ['count' => count($errors)])) ?></span><?php endif ?>
                    <a class="btn" href="<?= attr($isNew ? $listUrl : base_url('admin/model/' . (int) $model['id'] . '/' . $entryId . '/edit')) ?>"><?= esc(lang('Entries.discard')) ?></a>
                    <?php if ($isNew) : ?><button class="btn" type="submit" name="then" value="new"><?= esc(lang('Entries.createAnother')) ?></button><?php endif ?>
                    <?php if ($drafts) : ?>
                        <button class="btn" type="submit" name="status" value="draft"><?= esc(lang($status === 'published' ? 'Entries.unpublish' : 'Entries.saveDraft')) ?></button>
                        <button class="btn primary" type="submit" name="status" value="published"><span><?= esc(lang($status === 'published' ? 'Entries.save' : 'Entries.publish')) ?></span><span class="spin" aria-hidden="true"></span></button>
                    <?php else : ?>
                        <button class="btn primary" type="submit"><span><?= esc($isNew ? lang('Entries.create') : lang('Entries.save')) ?></span><span class="spin" aria-hidden="true"></span></button>
                    <?php endif ?>
                </div>
            <?php endif ?>
        </form>

        <?php if (! $isNew) : ?>
            <aside class="panel quiet details" aria-label="<?= attr(lang('Entries.details')) ?>">
                <header><h2><?= esc(lang('Entries.details')) ?></h2></header>
                <dl class="facts" style="padding: var(--s3) var(--s4)">
                    <dt><?= esc(lang('Entries.entryNumber')) ?></dt><dd class="mono"><?= $entryId ?></dd>
                    <?php if ($drafts) : ?><dt><?= esc(lang('Entries.statusColumn')) ?></dt><dd><?= ui('chip', ['label' => lang($status === 'draft' ? 'Entries.statusDraft' : 'Entries.statusPublished'), 'tone' => $status === 'draft' ? 'warn' : 'ok']) ?></dd><?php endif ?>
                    <dt><?= esc(lang('Entries.createdOn')) ?></dt><dd><?= $stamp($entry['created_at'] ?? null) ?></dd>
                    <dt><?= esc(lang('Entries.createdBy')) ?></dt><dd><?= esc((string) ($entry['created_by'] ?? '')) ?></dd>
                    <dt><?= esc(lang('Entries.editedOn')) ?></dt><dd><?= $stamp($entry['date_modified'] ?? null) ?></dd>
                    <dt><?= esc(lang('Entries.editedBy')) ?></dt><dd><?= esc((string) ($entry['edited_by'] ?? '')) ?></dd>
                </dl>
                <div class="details-links">
                    <?php if ($can['history']) : ?><a href="<?= attr(base_url('admin/model/' . (int) $model['id'] . '/' . $entryId . '/history')) ?>"><?= esc(lang('Entries.seeHistory')) ?></a><?php endif ?>
                    <?php if ($can['delete']) : ?>
                        <form method="post" action="<?= attr($formUrl . '/trash') ?>" hx-post="<?= attr($formUrl . '/trash') ?>" hx-confirm="<?= attr(lang('Entries.confirmTrashOne')) ?>">
                            <?= csrf_field() ?>
                            <button class="link-danger" type="submit"><?= esc(lang('Entries.trashThis')) ?></button>
                        </form>
                    <?php endif ?>
                </div>
            </aside>
        <?php endif ?>
    </div>
</div>
