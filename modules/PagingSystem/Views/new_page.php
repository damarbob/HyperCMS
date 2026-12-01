<?php
/**
 * The screen that makes a page. The address fills itself from the title until a person writes in it.
 *
 * @var array{title: string, address: string, header: ?int}   $values
 * @var array<string, string>                                 $errors  By the name of the box.
 * @var list<array{id: int, title: string, path: string}>     $headers
 * @var bool                                                  $drafts  Whether the new page starts as a draft.
 * @var array<string, string>                                 $urls
 */

use PagingSystem\Controllers\NewPage;
use PagingSystem\Libraries\PageAddress;

$state = json_encode(['title' => $values['title'], 'address' => $values['address'], 'own' => $values['address'] !== ''], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
$error = static fn (string $name): string => isset($errors[$name]) ? '<p class="error" id="p-' . $name . '-error">' . icon('alert') . '<span>' . esc($errors[$name]) . '</span></p>' : '';
$about = static fn (string $name): string => 'p-' . $name . '-help' . (isset($errors[$name]) ? ' p-' . $name . '-error' : '');
?>
<?= $this->extend('admin/layout/app') ?>

<?= $this->section('content') ?>
<div class="page-head">
    <div>
        <h1><?= esc(lang('PagingSystem.newPage')) ?></h1>
        <p><?= esc(lang($drafts ? 'PagingSystem.newPageDraftText' : 'PagingSystem.newPageText')) ?></p>
    </div>
</div>

<form class="stack" style="gap: var(--s4); max-width: 520px" method="post" action="<?= attr($urls['save']) ?>"
    x-data="<?= attr('{ ...' . $state . ", slug(text) { return text.normalize('NFKD').replace(/[\\u0300-\\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').slice(0, " . PageAddress::LIMIT . ").replace(/^-+|-+$/g, ''); } }") ?>">
    <?= csrf_field() ?>
    <div class="field<?= isset($errors['title']) ? ' invalid' : '' ?>">
        <label for="p-title"><?= esc(lang('PagingSystem.newTitle')) ?><span class="req" aria-hidden="true">*</span></label>
        <input id="p-title" class="input title" type="text" name="title" value="<?= attr($values['title']) ?>" x-model="title" @input="if (! own) address = slug(title)" required autofocus maxlength="<?= NewPage::TITLE_LIMIT ?>" autocomplete="off" aria-describedby="<?= $about('title') ?>">
        <p class="help" id="p-title-help"><?= esc(lang('PagingSystem.newTitleHelp')) ?></p>
        <?= $error('title') ?>
    </div>
    <div class="field<?= isset($errors['address']) ? ' invalid' : '' ?>">
        <label for="p-address"><?= esc(lang('PagingSystem.newAddress')) ?></label>
        <input id="p-address" class="input" type="text" name="address" value="<?= attr($values['address']) ?>" x-model="address" @input="own = address !== ''" maxlength="<?= PageAddress::LIMIT ?>" autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="<?= $about('address') ?>">
        <p class="help" id="p-address-help"><?= esc(lang('PagingSystem.newAddressHelp')) ?> <code><?= esc($urls['site']) ?><span x-text="address"><?= esc($values['address']) ?></span></code></p>
        <?= $error('address') ?>
    </div>
    <div class="field<?= isset($errors['header']) ? ' invalid' : '' ?>">
        <label for="p-header"><?= esc(lang('PagingSystem.newHeader')) ?></label>
        <select id="p-header" class="select" name="header" aria-describedby="<?= $about('header') ?>">
            <option value=""><?= esc(lang('PagingSystem.newHeaderDefault')) ?></option>
            <?php foreach ($headers as $header) : ?>
                <option value="<?= $header['id'] ?>"<?= $values['header'] === $header['id'] ? ' selected' : '' ?>><?= esc($header['title']) ?></option>
            <?php endforeach ?>
        </select>
        <p class="help" id="p-header-help"><?= esc(lang('PagingSystem.newHeaderHelp')) ?></p>
        <?= $error('header') ?>
    </div>
    <div class="row">
        <?= ui('button', ['label' => lang('PagingSystem.newCreate'), 'type' => 'submit', 'variant' => 'primary']) ?>
        <?= ui('button', ['label' => lang('PagingSystem.newCancel'), 'href' => $urls['list']]) ?>
    </div>
</form>
<?= $this->endSection() ?>
