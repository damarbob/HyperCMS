<?php
/**
 * The delivery keys of the content API.
 *
 * @var list<array<string, mixed>>        $columns
 * @var list<array<string, mixed>>        $rows
 * @var array{name: string, models: list<int>, all: bool, scopes: list<string>, expires: string} $values
 * @var string                            $error
 * @var array<int, string>                $choices The models the person may name, by id.
 * @var bool                              $mayAll
 * @var list<string>                      $scopes
 * @var array<string, string>|null        $newKey
 */
?>
<?= $this->extend('admin/layout/app') ?>

<?= $this->section('content') ?>
<div class="page-head">
    <div>
        <h1><?= esc(lang('ApiKeys.title')) ?></h1>
        <p><?= esc(lang('ApiKeys.text')) ?></p>
    </div>
</div>

<?php if (is_array($newKey)) : ?>
    <div class="alert ok" role="status">
        <?= icon('key') ?>
        <div class="stack" style="gap: var(--s2); min-width: 0">
            <strong><?= esc(lang('ApiKeys.created', ['name' => $newKey['name']])) ?></strong>
            <span><?= esc(lang('ApiKeys.copyNow')) ?></span>
            <code class="token-value" tabindex="0"><?= esc($newKey['key']) ?></code>
            <span class="muted"><?= esc(lang('ApiKeys.howToSend')) ?> <code>Authorization: Bearer <?= esc($newKey['key']) ?></code></span>
        </div>
    </div>
<?php endif ?>

<?php if ($rows === []) : ?>
    <div class="panel"><?= ui('emptyState', ['icon' => 'key', 'title' => lang('ApiKeys.noneTitle'), 'text' => lang('ApiKeys.noneText')]) ?></div>
<?php else : ?>
    <?= ui('table', ['caption' => lang('ApiKeys.title'), 'columns' => $columns, 'rows' => $rows]) ?>
<?php endif ?>

<section class="panel" aria-labelledby="key-new" style="margin-top: var(--s5); max-width: 760px">
    <header><h2 id="key-new"><?= esc(lang('ApiKeys.newTitle')) ?></h2></header>
    <form class="body stack" method="post" action="<?= attr(base_url('admin/api-keys')) ?>" x-data="{ all: <?= $values['all'] ? 'true' : 'false' ?> }">
        <?= csrf_field() ?>
        <?php if ($error !== '') : ?><div class="alert" role="alert"><?= icon('alert') ?><span><?= esc($error) ?></span></div><?php endif ?>
        <div class="field">
            <label for="k-name"><?= esc(lang('ApiKeys.name')) ?><span class="req" aria-hidden="true">*</span></label>
            <input id="k-name" class="input" type="text" name="name" value="<?= attr($values['name']) ?>" required maxlength="100" autocomplete="off" aria-describedby="k-name-help">
            <p class="help" id="k-name-help"><?= esc(lang('ApiKeys.nameHelp')) ?></p>
        </div>
        <fieldset class="field" style="border: 0; padding: 0; margin: 0">
            <legend><?= esc(lang('ApiKeys.models')) ?></legend>
            <div class="options">
                <?php if ($mayAll) : ?>
                    <label class="check"><input type="checkbox" name="all_models" value="1" x-model="all"<?= $values['all'] ? ' checked' : '' ?>> <span><?= esc(lang('ApiKeys.everyModel')) ?></span></label>
                <?php endif ?>
                <?php foreach ($choices as $modelId => $modelName) : ?>
                    <label class="check"><input type="checkbox" name="models[]" value="<?= (int) $modelId ?>" :disabled="all"<?= in_array((int) $modelId, $values['models'], true) ? ' checked' : '' ?>> <span><?= esc($modelName) ?></span></label>
                <?php endforeach ?>
            </div>
            <p class="help"><?= esc(lang('ApiKeys.modelsHelp')) ?></p>
        </fieldset>
        <fieldset class="field" style="border: 0; padding: 0; margin: 0">
            <legend><?= esc(lang('ApiKeys.scopes')) ?></legend>
            <div class="options">
                <?php foreach ($scopes as $scope) : ?>
                    <label class="check"><input type="checkbox" name="scopes[]" value="<?= attr($scope) ?>"<?= in_array($scope, $values['scopes'], true) ? ' checked' : '' ?>> <span><?= esc(lang('ApiKeys.scope_' . str_replace('.', '_', $scope))) ?> <code><?= esc($scope) ?></code></span></label>
                <?php endforeach ?>
            </div>
            <p class="help"><?= esc(lang('ApiKeys.scopesHelp')) ?></p>
        </fieldset>
        <div class="field">
            <label for="k-expires"><?= esc(lang('ApiKeys.expires')) ?></label>
            <input id="k-expires" class="input" type="date" name="expires" value="<?= attr($values['expires']) ?>" aria-describedby="k-expires-help">
            <p class="help" id="k-expires-help"><?= esc(lang('ApiKeys.expiresHelp')) ?></p>
        </div>
        <div><?= ui('button', ['label' => lang('ApiKeys.create'), 'type' => 'submit', 'variant' => 'primary', 'icon' => 'plus']) ?></div>
    </form>
</section>
<?= $this->endSection() ?>
