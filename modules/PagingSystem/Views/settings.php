<?php
/**
 * The settings of the site, and the models of the page module with one panel for each model it needs, with the model that
 * is chosen, the ones that fit, and a button that makes one.
 *
 * @var list<array<string, mixed>>                            $rows
 * @var \PagingSystem\Libraries\SiteSettings|null             $site
 * @var list<array{id: int, title: string, path: string}>     $pages
 * @var list<array{id: int, title: string, path: string}>     $headers
 * @var list<array{id: int, title: string, path: string}>     $footers
 * @var list<string>                                          $errors
 * @var array<string, string>                                 $urls
 */

$limits = \PagingSystem\Libraries\SiteSettings::LIMITS;
?>
<?= $this->extend('admin/layout/app') ?>

<?= $this->section('content') ?>
<div class="page-head">
    <div>
        <h1><?= esc(lang('PagingSystem.moduleName')) ?></h1>
        <p><?= esc(lang('PagingSystem.settingsText')) ?></p>
    </div>
</div>

<?php if ($site !== null) : ?>
    <?php
    $choice = static function (string $name, ?int $chosen, string $none, array $offered): string {
        $html = '<option value="">' . esc($none) . '</option>';
        // A chosen entry that is not offered, such as one that is a draft now, is kept so saving does not drop it.
        if ($chosen !== null && ! in_array($chosen, array_column($offered, 'id'), true)) {
            $html .= '<option value="' . $chosen . '" selected>' . esc(lang('PagingSystem.siteEntryGone', ['id' => $chosen])) . '</option>';
        }
        foreach ($offered as $page) {
            $html .= '<option value="' . $page['id'] . '"' . ($chosen === $page['id'] ? ' selected' : '') . '>' . esc($page['title'] . ($page['path'] === '' ? '' : ' (/' . $page['path'] . ')')) . '</option>';
        }

        return '<select id="s-' . $name . '" class="select" name="' . $name . '" aria-describedby="s-' . $name . '-help">' . $html . '</select>';
    };
    $tags = $site->meta === [] ? [['name' => '', 'content' => '']] : $site->meta;
    ?>
    <section class="panel" aria-labelledby="site-settings" style="margin-bottom: var(--s5)">
        <header><h2 id="site-settings"><?= esc(lang('PagingSystem.siteTitle')) ?></h2></header>
        <form class="body stack" action="<?= attr($urls['site']) ?>" method="post">
            <?= csrf_field() ?>
            <?php foreach ($errors as $error) : ?>
                <div class="alert" role="alert"><?= icon('alert') ?><span><?= esc($error) ?></span></div>
            <?php endforeach ?>

            <div class="field" style="max-width: 420px">
                <label for="s-homePage"><?= esc(lang('PagingSystem.siteHome')) ?></label>
                <?= $choice('homePage', $site->homePage, lang('PagingSystem.siteHomeNone'), $pages) ?>
                <p class="help" id="s-homePage-help"><?= esc(lang('PagingSystem.siteHomeHelp')) ?></p>
            </div>
            <div class="field" style="max-width: 420px">
                <label for="s-notFoundPage"><?= esc(lang('PagingSystem.siteMissing')) ?></label>
                <?= $choice('notFoundPage', $site->notFoundPage, lang('PagingSystem.siteMissingNone'), $pages) ?>
                <p class="help" id="s-notFoundPage-help"><?= esc(lang('PagingSystem.siteMissingHelp')) ?></p>
            </div>
            <div class="field" style="max-width: 420px">
                <label for="s-defaultHeader"><?= esc(lang('PagingSystem.siteHeader')) ?></label>
                <?= $choice('defaultHeader', $site->defaultHeader, lang('PagingSystem.siteNoPart'), $headers) ?>
                <p class="help" id="s-defaultHeader-help"><?= esc(lang('PagingSystem.siteHeaderHelp')) ?></p>
            </div>
            <div class="field" style="max-width: 420px">
                <label for="s-defaultFooter"><?= esc(lang('PagingSystem.siteFooter')) ?></label>
                <?= $choice('defaultFooter', $site->defaultFooter, lang('PagingSystem.siteNoPart'), $footers) ?>
                <p class="help" id="s-defaultFooter-help"><?= esc(lang('PagingSystem.siteFooterHelp')) ?></p>
            </div>
            <div class="field" style="max-width: 200px">
                <label for="s-language"><?= esc(lang('PagingSystem.siteLanguage')) ?></label>
                <input id="s-language" class="input" type="text" name="language" value="<?= attr($site->language) ?>" maxlength="<?= $limits['language'] ?>" autocomplete="off" spellcheck="false" aria-describedby="s-language-help">
                <p class="help" id="s-language-help"><?= esc(lang('PagingSystem.siteLanguageHelp')) ?></p>
            </div>
            <div class="field" style="max-width: 420px">
                <label for="s-titlePattern"><?= esc(lang('PagingSystem.sitePattern')) ?></label>
                <input id="s-titlePattern" class="input" type="text" name="titlePattern" value="<?= attr($site->titlePattern) ?>" maxlength="<?= $limits['titlePattern'] ?>" autocomplete="off" aria-describedby="s-titlePattern-help">
                <p class="help" id="s-titlePattern-help"><?= esc(lang('PagingSystem.sitePatternHelp')) ?></p>
            </div>
            <div class="field">
                <label for="s-description"><?= esc(lang('PagingSystem.siteDescription')) ?></label>
                <textarea id="s-description" class="textarea" name="description" rows="3" maxlength="<?= $limits['description'] ?>" aria-describedby="s-description-help"><?= esc($site->description) ?></textarea>
                <p class="help" id="s-description-help"><?= esc(lang('PagingSystem.siteDescriptionHelp')) ?></p>
            </div>

            <?php
            // The tags that are saved are plain inputs, so saving without scripts keeps them. A script adds and removes rows.
            $row = static function (string $name, string $content, string $remove) use ($limits): string {
                $box = static fn (string $key, string $flex, int $most): string => '<input class="input" style="flex: ' . $flex . '" type="text" maxlength="' . $most . '" autocomplete="off" spellcheck="false" aria-label="' . attr(lang('PagingSystem.siteMeta' . $key)) . '" placeholder="' . attr(lang('PagingSystem.siteMeta' . $key)) . '" ';

                return '<div class="row" data-tag>'
                    . $box('Name', '1 1 160px', 100) . $name . '>'
                    . $box('Content', '3 1 260px', $limits['metaContent']) . $content . '>'
                    . '<button class="btn quiet small" type="button" ' . $remove . '>' . esc(lang('PagingSystem.siteMetaRemove')) . '</button>'
                    . '</div>';
            };
            ?>
            <fieldset class="field" style="border: 0; padding: 0; margin: 0" x-data="{ added: [], next: <?= count($tags) ?> }">
                <legend><?= esc(lang('PagingSystem.siteMeta')) ?></legend>
                <?php foreach ($tags as $i => $tag) : ?>
                    <?= $row('name="meta[' . $i . '][name]" value="' . attr($tag['name']) . '"', 'name="meta[' . $i . '][content]" value="' . attr($tag['content']) . '"', '@click="$el.closest(\'[data-tag]\').remove()"') ?>
                <?php endforeach ?>
                <template x-for="key in added" :key="key">
                    <?= $row(':name="\'meta[\' + key + \'][name]\'"', ':name="\'meta[\' + key + \'][content]\'"', '@click="added = added.filter((one) => one !== key)"') ?>
                </template>
                <div>
                    <button class="btn small" type="button" @click="added.push(next++)"><?= icon('plus') ?><span><?= esc(lang('PagingSystem.siteMetaAdd')) ?></span></button>
                </div>
                <p class="help"><?= esc(lang('PagingSystem.siteMetaHelp')) ?></p>
            </fieldset>

            <?php
            // As with the tags, the saved rows are plain fields and a script adds and removes rows. A person who may not use
            // unfiltered HTML sees the stored scripts as text, and can add style sheets only.
            $kinds  = ['style' => lang('PagingSystem.siteAssetStyle'), 'script' => lang('PagingSystem.siteAssetScript')];
            $places = ['head' => lang('PagingSystem.siteAssetHead'), 'body' => lang('PagingSystem.siteAssetBody')];
            $select = static function (string $label, array $options, string $chosen, string $name): string {
                $html = '';
                foreach ($options as $value => $text) {
                    $html .= '<option value="' . $value . '"' . ($value === $chosen ? ' selected' : '') . '>' . esc($text) . '</option>';
                }

                return '<select class="select" style="flex: 0 1 150px" aria-label="' . attr($label) . '" ' . $name . '>' . $html . '</select>';
            };
            $assetRow = static function (string $type, string $url, string $placement, array $names, string $remove) use ($kinds, $places, $select, $mayCode, $limits): string {
                return '<div class="row" data-asset>'
                    . $select(lang('PagingSystem.siteAssetType'), $mayCode ? $kinds : ['style' => $kinds['style']], $type, $names[0])
                    . '<input class="input" style="flex: 3 1 260px" type="text" maxlength="' . $limits['assetUrl'] . '" autocomplete="off" spellcheck="false" aria-label="' . attr(lang('PagingSystem.siteAssetUrl')) . '" placeholder="' . attr(lang('PagingSystem.siteAssetUrl')) . '" ' . $names[1] . ' value="' . attr($url) . '">'
                    . $select(lang('PagingSystem.siteAssetPlace'), $places, $placement, $names[2])
                    . '<button class="btn quiet small" type="button" ' . $remove . '>' . esc(lang('PagingSystem.siteMetaRemove')) . '</button>'
                    . '</div>';
            };
            ?>
            <fieldset class="field" style="border: 0; padding: 0; margin: 0" x-data="{ added: [], next: <?= count($site->assets) ?> }">
                <legend><?= esc(lang('PagingSystem.siteAssets')) ?></legend>
                <?php foreach ($site->assets as $i => $asset) : ?>
                    <?php if ($asset['type'] === 'script' && ! $mayCode) : ?>
                        <div class="row" data-asset><span class="chip"><?= esc($kinds['script']) ?></span><code><?= esc($asset['url']) ?></code><span class="muted"><?= esc($places[$asset['placement']]) ?></span></div>
                    <?php else : ?>
                        <?= $assetRow($asset['type'], $asset['url'], $asset['placement'], ['name="assets[' . $i . '][type]"', 'name="assets[' . $i . '][url]"', 'name="assets[' . $i . '][placement]"'], '@click="$el.closest(\'[data-asset]\').remove()"') ?>
                    <?php endif ?>
                <?php endforeach ?>
                <template x-for="key in added" :key="key">
                    <?= $assetRow('style', '', 'head', [':name="\'assets[\' + key + \'][type]\'"', ':name="\'assets[\' + key + \'][url]\'"', ':name="\'assets[\' + key + \'][placement]\'"'], '@click="added = added.filter((one) => one !== key)"') ?>
                </template>
                <div>
                    <button class="btn small" type="button" @click="added.push(next++)"><?= icon('plus') ?><span><?= esc(lang('PagingSystem.siteAssetAdd')) ?></span></button>
                </div>
                <p class="help"><?= esc(lang($mayCode ? 'PagingSystem.siteAssetHelp' : 'PagingSystem.siteAssetLocked')) ?></p>
            </fieldset>

            <div class="field">
                <label for="s-headCode"><?= esc(lang('PagingSystem.siteHeadCode')) ?></label>
                <textarea id="s-headCode" class="textarea code-area" style="min-height: 180px" name="headCode" spellcheck="false" autocomplete="off" maxlength="<?= $limits['headCode'] ?>" aria-describedby="s-headCode-help"<?= $mayCode ? '' : ' readonly' ?>><?= esc($site->headCode) ?></textarea>
                <p class="help" id="s-headCode-help"><?= esc(lang($mayCode ? 'PagingSystem.siteHeadCodeHelp' : 'PagingSystem.siteHeadCodeLocked')) ?></p>
            </div>

            <div><?= ui('button', ['label' => lang('PagingSystem.siteSave'), 'type' => 'submit', 'variant' => 'primary']) ?></div>
        </form>
    </section>
<?php endif ?>

<form class="stack" style="gap: var(--s5)" action="<?= attr($urls['save']) ?>" method="post">
    <?= csrf_field() ?>
    <?php foreach ($rows as $row) : ?>
        <section class="panel" aria-labelledby="m-<?= attr($row['key']) ?>">
            <header><h2 id="m-<?= attr($row['key']) ?>"><?= esc($row['label']) ?></h2></header>
            <div class="body stack" style="gap: var(--s3)">
                <p class="muted"><?= esc($row['description']) ?></p>

                <?php if ($row['current'] !== null && ! $row['valid']) : ?>
                    <div class="alert warn" role="status"><?= icon('alert') ?><span><?= esc(lang('PagingSystem.chosenNoLongerFits')) ?></span></div>
                <?php endif ?>

                <?php if ($row['fitting'] === []) : ?>
                    <p><?= esc(lang('PagingSystem.noModelFits')) ?></p>
                    <div>
                        <button class="btn primary" type="submit" formaction="<?= attr($urls['make'] . $row['key']) ?>"><?= esc(lang('PagingSystem.makeModel', ['name' => $row['label']])) ?></button>
                    </div>
                <?php else : ?>
                    <div class="field" style="max-width: 360px">
                        <label for="f-<?= attr($row['key']) ?>"><?= esc(lang('PagingSystem.chosenModel')) ?></label>
                        <select id="f-<?= attr($row['key']) ?>" class="select" name="models[<?= attr($row['key']) ?>]">
                            <?php if (! $row['valid']) : ?><option value=""><?= esc(lang('PagingSystem.noneChosen')) ?></option><?php endif ?>
                            <?php foreach ($row['fitting'] as $model) : ?>
                                <option value="<?= (int) $model['id'] ?>"<?= $row['current'] === $model['id'] ? ' selected' : '' ?>><?= esc($model['name']) ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>
                    <div>
                        <button class="btn quiet small" type="submit" formaction="<?= attr($urls['make'] . $row['key']) ?>"><?= esc(lang('PagingSystem.makeAnother', ['name' => $row['label']])) ?></button>
                    </div>
                <?php endif ?>
            </div>
        </section>
    <?php endforeach ?>

    <div><?= ui('button', ['label' => lang('Admin.save'), 'type' => 'submit', 'variant' => 'primary']) ?></div>
</form>
<?= $this->endSection() ?>
