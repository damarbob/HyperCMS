<?php
/**
 * The page editor: a thin top bar of the admin and GrapesJS filling the rest of the window.
 *
 * GrapesJS draws its own panels, and only its documented colour variables are set, in `ui/editor.css`, so the editor follows
 * the colour scheme of the admin and nothing in it is restyled by hand. The bar above it is made of the admin's own parts.
 * The script `ui/editor.js` reads what it needs from the JSON block below.
 *
 * @var array<string, mixed> $editor The data for the script.
 * @var string               $title
 */

$hyperConfig = config(\Config\Hyper::class);
$theme       = admin_theme();
$version     = esc((string) $hyperConfig->appVersion, 'url');
$asset       = static fn (string $path): string => attr(base_url('assets/' . $path) . '?v=' . $version);
$module      = static fn (string $path): string => attr(module_assets_url('PagingSystem', $path));
$labels      = $editor['labels'];
?>
<!doctype html>
<html lang="<?= attr(service('request')->getLocale()) ?>"<?= $theme !== 'system' ? ' data-theme="' . attr($theme) . '"' : '' ?>
    data-error-text="<?= attr(lang('Ui.requestFailed')) ?>" data-offline-text="<?= attr(lang('Ui.offline')) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="csrf-header" content="<?= attr(csrf_header()) ?>">
    <meta name="csrf-token" content="<?= attr(csrf_hash()) ?>">
    <meta name="site-base" content="<?= attr(base_url()) ?>">
    <title><?= esc($title) ?></title>

    <link rel="stylesheet" href="<?= $asset('ui/tokens.css') ?>">
    <link rel="stylesheet" href="<?= $asset('ui/base.css') ?>">
    <link rel="stylesheet" href="<?= $asset('ui/components.css') ?>">

    <?php // GrapesJS, its icon font and its plugins are third party files kept in the module, at the versions they were tried with. ?>
    <link rel="stylesheet" href="<?= $module('lib/grapesjs/grapes.min.css') ?>">
    <link rel="stylesheet" href="<?= $module('lib/font-awesome/css/font-awesome.min.css') ?>">
    <link rel="stylesheet" href="<?= $module('lib/grapick/grapick.min.css') ?>">
    <link rel="stylesheet" href="<?= $asset('ui/editor.css') ?>">

    <script src="<?= $asset('ui/ui.js') ?>" defer></script>
    <script src="<?= $asset('ui/media.js') ?>" defer></script>
    <script src="<?= $asset('vendor/htmx.org/dist/htmx.min.js') ?>" defer></script>
    <script src="<?= $asset('vendor/alpinejs/dist/cdn.min.js') ?>" defer></script>
</head>

<body class="editor-app">
    <header class="editor-bar">
        <a class="btn quiet" href="<?= attr($editor['back']) ?>"><?= icon('chevron-left') ?><span><?= esc($labels['back']) ?></span></a>
        <h1 class="editor-title"><?= esc($editor['pageTitle']) ?></h1>

        <div class="seg" role="group" aria-label="<?= attr($labels['devices']) ?>" id="editor-devices">
            <?php foreach (['desktop', 'tablet', 'mobileLandscape', 'mobilePortrait'] as $device) : ?>
                <button type="button" data-device="<?= attr($device) ?>" aria-pressed="<?= $device === 'desktop' ? 'true' : 'false' ?>"><?= esc($labels[$device]) ?></button>
            <?php endforeach ?>
        </div>

        <?php // The button shows only for a site that has a header or a footer, since it hides nothing else. ?>
        <?php if (array_filter($editor['parts'], static fn (array $part): bool => in_array($part['kind'], ['header', 'footer'], true))) : ?>
            <div class="seg" role="group" aria-label="<?= attr($labels['parts']) ?>">
                <button type="button" id="editor-parts" aria-pressed="true"><?= esc($labels['parts']) ?></button>
            </div>
        <?php endif ?>

        <div class="editor-actions">
            <button class="btn icon-only quiet" type="button" id="editor-undo" aria-label="<?= attr($labels['undo']) ?>" title="<?= attr($labels['undo']) ?>" disabled><?= icon('undo') ?></button>
            <button class="btn icon-only quiet" type="button" id="editor-redo" aria-label="<?= attr($labels['redo']) ?>" title="<?= attr($labels['redo']) ?>" disabled><?= icon('redo') ?></button>
            <span class="editor-state muted" id="editor-state" role="status"></span>
            <button class="btn primary" type="button" id="editor-save"><?= icon('check') ?><span><?= esc($labels['save']) ?></span><span class="spin" aria-hidden="true"></span></button>
        </div>
    </header>

    <div id="gjs"></div>

    <?= ui('toasts', ['initial' => []]) ?>

    <script type="application/json" id="editor-data"><?= json_encode($editor, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>

    <script src="<?= $module('lib/grapesjs/grapes.min.js') ?>"></script>
    <?php foreach (['parser-postcss', 'custom-code', 'tui-image-editor', 'style-gradient', 'style-bg', 'style-filter'] as $plugin) : ?>
        <script src="<?= $module('lib/plugins/grapesjs-' . $plugin . '.min.js') ?>"></script>
    <?php endforeach ?>

    <?php // The Bootstrap 5 plugins. Each file only makes one plugin available, and the editor script uses them when the site loads Bootstrap or the page was saved with their components. Modules run in the order of the page, before the editor script. ?>
    <?php foreach (['grapesjs-blocks-bootstrap-5.min', 'grapesjs-bootstrap-grid-system', 'grapesjs-bootstrap-card', 'grapesjs-bootstrap-button', 'grapesjs-bootstrap-typography', 'grapesjs-bootstrap-accordion', 'grapesjs-bootstrap-carousel', 'grapesjs-bootstrap-forms', 'grapesjs-bootstrap-alert', 'grapesjs-bootstrap-badge', 'grapesjs-bootstrap-breadcrumb', 'grapesjs-bootstrap-dropdown', 'grapesjs-bootstrap-navbar'] as $block) : ?>
        <script type="module" src="<?= $module('blocks/bootstrap5/' . $block . '.js') ?>"></script>
    <?php endforeach ?>
    <script type="module" src="<?= $asset('ui/editor.js') ?>"></script>
</body>
</html>
