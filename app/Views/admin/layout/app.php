<?php
/**
 * The shell of the new admin: a rail on the canvas, a top bar, and the page on a rounded sheet.
 *
 * A page extends it with `$this->extend('admin/layout/app')` and writes its body in the `content` section. It may set
 * `$crumbs`, a list of `[label, address]` pairs where the last one has no address, and `$title`.
 */

use App\Libraries\RailMenu;

$hyperConfig = config(\Config\Hyper::class);
$siteName    = site_name();
$user        = auth()->user();
$theme       = admin_theme();
$version     = esc((string) $hyperConfig->appVersion, 'url');
$asset       = static fn (string $path): string => attr(base_url('assets/' . $path) . '?v=' . $version);

$rail       = RailMenu::prepare($menu ?? [], (string) parse_url(current_url(), PHP_URL_PATH));
$railMini   = service('request')->getCookie('hyper_rail') === 'mini';

// One link of the rail. The collapsed rail shows only the icon, or the letters of the name when the icon is unknown.
$railLink = static function (array $item, string $class = ''): string {
    $class = trim($class . ($item['monogram'] !== null ? ' marked' : ''));

    return '<a href="' . attr($item['url']) . '"' . ($class !== '' ? ' class="' . $class . '"' : '') . ($item['current'] ? ' aria-current="page"' : '') . '>'
        . icon($item['icon'])
        . ($item['monogram'] !== null ? '<b class="monogram" aria-hidden="true">' . esc($item['monogram']) . '</b>' : '')
        . '<span class="text">' . esc($item['text']) . '</span>'
        . (isset($item['count']) ? '<span class="count">' . esc((string) $item['count']) . '</span>' : '')
        . '</a>';
};

// Messages the last request queued for this page become toasts.
$flash = [];
foreach (['success' => 'ok', 'info' => 'ok', 'warning' => 'warn', 'error' => 'bad'] as $key => $type) {
    $queued = session()->getFlashdata($key);
    foreach ($queued === null ? [] : (array) $queued as $text) {
        $flash[] = ['type' => $type, 'message' => (string) $text];
    }
}

$crumbs   = $crumbs ?? [];
$username = $user !== null ? (string) $user->username : '';
$initials = mb_strtoupper(mb_substr($username !== '' ? $username : '?', 0, 2));
?>
<!doctype html>
<html lang="<?= attr($locale ?? service('request')->getLocale()) ?>"<?= $theme !== 'system' ? ' data-theme="' . attr($theme) . '"' : '' ?>
    data-error-text="<?= attr(lang('Ui.requestFailed')) ?>" data-offline-text="<?= attr(lang('Ui.offline')) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-header" content="<?= attr(csrf_header()) ?>">
    <meta name="csrf-token" content="<?= attr(csrf_hash()) ?>">
    <meta name="assets-base" content="<?= attr(base_url('assets/')) ?>">
    <meta name="site-base" content="<?= attr(base_url()) ?>">
    <title><?= esc($title ?? $siteName) ?></title>
    <link rel="icon" href="<?= attr(base_url('favicon.svg')) ?>" type="image/svg+xml">
    <link rel="icon" href="<?= attr(base_url('favicon.ico')) ?>" sizes="48x48">
    <link rel="stylesheet" href="<?= $asset('ui/tokens.css') ?>">
    <link rel="stylesheet" href="<?= $asset('ui/base.css') ?>">
    <link rel="stylesheet" href="<?= $asset('ui/components.css') ?>">
    <?= $this->renderSection('head') ?>
    <script src="<?= $asset('ui/ui.js') ?>" defer></script>
    <script src="<?= $asset('vendor/htmx.org/dist/htmx.min.js') ?>" defer></script>
    <script src="<?= $asset('vendor/alpinejs/dist/cdn.min.js') ?>" defer></script>
</head>

<body>
    <a class="skip" href="#content"><?= esc(lang('Ui.skipToContent')) ?></a>

    <div class="shell<?= $railMini ? ' rail-mini' : '' ?>" x-data="shell(<?= $railMini ? 'true' : 'false' ?>)" :class="{ 'rail-mini': mini }" @keydown.escape.window="close()">
        <aside class="rail" id="rail" :class="{ open: menu }" aria-label="<?= attr(lang('Ui.mainNav')) ?>"
            @mouseover="showTip($event)" @focusin="showTip($event)" @mouseleave="hideTip()" @focusout="hideTip()" @scroll.passive="hideTip()">
            <a class="brand" href="<?= attr(base_url('admin/dashboard')) ?>">
                <span class="logo"><?= logo_mark() ?></span>
                <span class="text"><?= esc($siteName) ?></span>
            </a>

            <nav>
                <?php foreach ($rail as $group) : ?>
                    <?php if ($group['label'] !== '') : ?><div class="group"><?= esc($group['label']) ?></div><?php endif ?>
                    <?php foreach ($group['items'] as $item) : ?>
                        <?= $railLink($item) ?>
                        <?php if ($item['open'] && $item['children'] !== []) : ?>
                            <div class="subs">
                                <?php foreach ($item['children'] as $child) : ?>
                                    <?= $railLink($child, 'sub') ?>
                                <?php endforeach ?>
                            </div>
                        <?php endif ?>
                    <?php endforeach ?>
                <?php endforeach ?>
            </nav>

            <div class="foot"><span class="pip"></span><span class="text"><?= esc(lang('Ui.version', ['version' => $hyperConfig->appVersion])) ?></span></div>
        </aside>
        <!-- The name of an item of the collapsed rail. It is outside the rail, which would cut it off. -->
        <div class="rail-tip" aria-hidden="true" x-cloak x-show="tip" :style="tip ? { top: tip.top + 'px', left: tip.left + 'px' } : {}">
            <span x-text="tip ? tip.text : ''"></span><span class="count" x-text="tip ? tip.count : ''"></span>
        </div>
        <div class="scrim" :class="{ open: menu }" @click="close()"></div>

        <div class="main">
            <div class="progress" aria-hidden="true"></div>
            <header class="topbar">
                <button class="icon-btn menu-toggle" type="button" x-ref="toggle" @click="toggle()" :aria-expanded="expanded" aria-controls="rail"
                    aria-label="<?= attr(lang('Ui.openMenu')) ?>" data-open="<?= attr(lang('Ui.openMenu')) ?>" data-close="<?= attr(lang('Ui.closeMenu')) ?>"
                    data-expand="<?= attr(lang('Ui.expandMenu')) ?>" data-collapse="<?= attr(lang('Ui.collapseMenu')) ?>"
                    :aria-label="$el.dataset[action]" :title="$el.dataset[action]"><?= icon('menu') ?></button>

                <?php if ($crumbs !== []) : ?>
                    <nav aria-label="<?= attr(lang('Ui.breadcrumb')) ?>">
                        <ol class="crumbs">
                            <?php foreach ($crumbs as [$label, $href]) : ?>
                                <li><?= $href !== null ? '<a href="' . attr($href) . '">' . esc($label) . '</a>' : '<span aria-current="page">' . esc($label) . '</span>' ?></li>
                            <?php endforeach ?>
                        </ol>
                    </nav>
                <?php endif ?>

                <div class="spacer"></div>
                <?= $this->renderSection('topbar') ?>

                <div class="theme" role="group" aria-label="<?= attr(lang('Ui.colourScheme')) ?>" x-data="theme('<?= attr($theme) ?>', '<?= attr(base_url('admin/theme')) ?>')">
                    <button type="button" :aria-pressed="choice === 'system'" @click="set('system')" aria-label="<?= attr(lang('Ui.followSystem')) ?>" title="<?= attr(lang('Ui.followSystem')) ?>"><?= icon('monitor') ?></button>
                    <button type="button" :aria-pressed="choice === 'light'" @click="set('light')" aria-label="<?= attr(lang('Ui.light')) ?>" title="<?= attr(lang('Ui.light')) ?>"><?= icon('sun') ?></button>
                    <button type="button" :aria-pressed="choice === 'dark'" @click="set('dark')" aria-label="<?= attr(lang('Ui.dark')) ?>" title="<?= attr(lang('Ui.dark')) ?>"><?= icon('moon') ?></button>
                </div>

                <?php if ($user !== null) : ?>
                    <div class="who" style="position: relative" x-data="menu" @keydown.escape="close()" @click.outside="close()">
                        <button class="icon-btn" type="button" style="width: auto; padding: 0 4px; gap: 8px; display: inline-flex; align-items: center" aria-haspopup="menu" :aria-expanded="open" @click="toggle()" aria-label="<?= attr(lang('Ui.account')) ?>">
                            <span class="avatar" aria-hidden="true"><?= esc($initials) ?></span><span><?= esc($username) ?></span>
                        </button>
                        <div class="menu" role="menu" x-ref="list" x-show="open" x-cloak style="right: 0; top: 40px" @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)">
                            <a role="menuitem" href="<?= attr(base_url('admin/profile')) ?>"><?= icon('user') ?><?= esc(lang('Ui.profile')) ?></a>
                            <hr>
                            <a role="menuitem" href="<?= attr(url_to('logout')) ?>"><?= icon('logout') ?><?= esc(lang('Ui.signOut')) ?></a>
                        </div>
                    </div>
                <?php endif ?>
            </header>

            <main class="page" id="content" tabindex="-1">
                <?= $this->renderSection('content') ?>
            </main>
        </div>
    </div>

    <?= ui('toasts', ['initial' => $flash]) ?>
    <?= ui('modal', ['id' => 'confirm-dialog', 'title' => lang('Ui.confirmTitle'), 'body' => '<p data-confirm-text></p>', 'danger' => true]) ?>
    <?= $this->renderSection('scripts') ?>
</body>

</html>
