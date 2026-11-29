<?php
/**
 * The settings of the signed-in person and, for those who manage settings, of the site.
 *
 * @var int       $perPage
 * @var list<int> $perPages
 * @var bool      $manages
 * @var bool      $twoFactor
 * @var bool      $hasSender
 * @var string    $siteName
 * @var string    $sender       The address mail is sent from, or nothing.
 * @var bool      $registration
 * @var string    $error
 */
?>
<?= $this->extend('admin/layout/app') ?>

<?= $this->section('content') ?>
<div class="page-head">
    <div>
        <h1><?= esc(lang('Admin.settings')) ?></h1>
        <p><?= esc(lang('Admin.general')) ?></p>
    </div>
</div>

<?php if ($error !== '') : ?><div class="alert" role="alert"><?= icon('alert') ?><span><?= esc($error) ?></span></div><?php endif ?>

<form class="stack" style="gap: var(--s5)" action="<?= attr(base_url('admin/settings/update')) ?>" method="post">
    <?= csrf_field() ?>
    <section class="panel" aria-labelledby="s-mine">
        <header><h2 id="s-mine"><?= esc(lang('Profile.settingsMine')) ?></h2></header>
        <div class="body">
            <div class="field" style="max-width: 320px">
                <label for="s-per-page"><?= esc(lang('Admin.datatableEntriesPerPage')) ?></label>
                <select id="s-per-page" class="select" name="general_datatable_entries_per_page" aria-describedby="s-per-page-help">
                    <?php foreach ($perPages as $option) : ?><option value="<?= (int) $option ?>"<?= $perPage === $option ? ' selected' : '' ?>><?= (int) $option ?></option><?php endforeach ?>
                </select>
                <p class="help" id="s-per-page-help"><?= esc(lang('Admin.howManyEntriesDisplay')) ?></p>
            </div>
        </div>
    </section>

    <?php if ($manages) : ?>
        <section class="panel" aria-labelledby="s-site">
            <header><h2 id="s-site"><?= esc(lang('Profile.settingsSite')) ?></h2></header>
            <div class="body stack" style="gap: var(--s5)">
                <div class="field" style="max-width: 320px">
                    <label for="s-site-name"><?= esc(lang('Profile.siteName')) ?></label>
                    <input id="s-site-name" class="input" type="text" name="site_name" value="<?= attr($siteName) ?>" maxlength="60" required aria-describedby="s-site-name-help">
                    <p class="help" id="s-site-name-help"><?= esc(lang('Profile.siteNameText')) ?></p>
                </div>
                <input type="hidden" name="registration" value="0">
                <label class="switch">
                    <input type="checkbox" name="registration" value="1"<?= $registration ? ' checked' : '' ?>>
                    <span>
                        <strong><?= esc(lang('Profile.registrationSetting')) ?></strong>
                        <span class="muted"><?= esc(lang('Profile.registrationSettingText')) ?></span>
                        <span class="muted"><?= esc(lang('Profile.registrationSettingEnv')) ?></span>
                    </span>
                </label>
                <label class="switch">
                    <input type="checkbox" name="two_factor" value="1"<?= $twoFactor ? ' checked' : '' ?>>
                    <span>
                        <strong><?= esc(lang('Profile.twoFactorSetting')) ?></strong>
                        <span class="muted"><?= esc(lang('Profile.twoFactorSettingText')) ?></span>
                        <span class="muted"><?= esc(lang('Profile.twoFactorRecovery')) ?></span>
                        <?php if (! $hasSender) : ?><span class="muted"><?= esc(lang('Profile.twoFactorNeedsSender')) ?></span><?php endif ?>
                    </span>
                </label>
                <div class="field">
                    <p><?= esc($hasSender ? lang('Profile.testEmailSender', ['email' => $sender]) : lang('Profile.testEmailNoSender')) ?></p>
                    <?php // The button belongs to the form below, so pressing Enter in a box above never sends mail. ?>
                    <div><?= ui('button', ['label' => lang('Profile.testEmailSend'), 'type' => 'submit', 'icon' => 'mail', 'attrs' => ['form' => 'test-email']]) ?></div>
                </div>
            </div>
        </section>
    <?php endif ?>

    <div><?= ui('button', ['label' => lang('Admin.save'), 'type' => 'submit', 'variant' => 'primary']) ?></div>
</form>

<?php if ($manages) : ?>
    <form id="test-email" method="post" action="<?= attr(base_url('admin/settings/test-email')) ?>" hx-post="<?= attr(base_url('admin/settings/test-email')) ?>" hx-swap="none" hx-disabled-elt="[form='test-email']">
        <?= csrf_field() ?>
    </form>
<?php endif ?>
<?= $this->endSection() ?>
