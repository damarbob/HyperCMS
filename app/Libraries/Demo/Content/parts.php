<?php

// The header and the footer of the demo site, and the settings it carries on every page.
//
// The mark is the Hyper mark of the admin, an H drawn as a constellation, in a round tile. Each copy gets its own gradient id,
// since a page that holds the mark twice must not hold one id twice.

$mark = static fn (string $id): string => '<span class="logo"><svg viewBox="29.5 28.5 76 76" aria-hidden="true" focusable="false">'
    . '<defs><linearGradient id="' . $id . '" gradientUnits="userSpaceOnUse" x1="48" y1="67" x2="87" y2="68"><stop offset="0" stop-color="currentColor" stop-opacity="0"/><stop offset="1" stop-color="currentColor"/></linearGradient></defs>'
    . '<path d="M48 67 L84 62 L84 74 Z" fill="url(#' . $id . ')"/>'
    . '<g fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"><path d="M45 38 L48 67 L45 96"/><path d="M90 40 L87 68 L90 95"/></g>'
    . '<circle cx="87" cy="68" r="13" fill="currentColor" fill-opacity=".25"/><circle cx="87" cy="68" r="7"/>'
    . '<path d="M45 29 L46.8 36.2 L54 38 L46.8 39.8 L45 47 L43.2 39.8 L36 38 L43.2 36.2 Z M48 56 L50.2 64.8 L59 67 L50.2 69.2 L48 78 L45.8 69.2 L37 67 L45.8 64.8 Z M45 88 L46.6 94.4 L53 96 L46.6 97.6 L45 104 L43.4 97.6 L37 96 L43.4 94.4 Z M90 32 L91.6 38.4 L98 40 L91.6 41.6 L90 48 L88.4 41.6 L82 40 L88.4 38.4 Z M90 86 L91.8 93.2 L99 95 L91.8 96.8 L90 104 L88.2 96.8 L81 95 L88.2 93.2 Z"/>'
    . '</svg></span>';
$markHead = $mark('hm-head');
$markFoot = $mark('hm-foot');

return [
    'header' => <<<HTML
<a class="skip" href="#main">Skip to content</a>
<header class="site-head">
  <div class="wrap">
    <a class="brand" href="/">{$markHead}HyperCMS</a>
    <details class="menu-toggle"><summary>Menu</summary></details>
    <nav class="site-nav" aria-label="Main">
      <a href="/features">Features</a>
      <a href="/how-it-works">How it works</a>
      <a href="/modules">Modules</a>
      <a href="/get-started">Get started</a>
      <a href="/about">About</a>
      <a class="tool" href="https://github.com/damarbob/HyperCMS">GitHub</a>
    </nav>
  </div>
</header>
HTML,

    'footer' => <<<HTML
<footer class="site-foot">
  <div class="wrap">
    <div class="foot-grid">
      <div>
        <a class="brand" href="/">{$markFoot}HyperCMS</a>
        <p style="margin-top:1rem;max-width:26em">A content management system built around models. You describe a kind of content once, and the entry form and the API follow from it.</p>
      </div>
      <div>
        <h4>Read</h4>
        <ul>
          <li><a href="/features">Features</a></li>
          <li><a href="/how-it-works">How it works</a></li>
          <li><a href="/modules">Modules</a></li>
          <li><a href="/get-started">Get started</a></li>
        </ul>
      </div>
      <div>
        <h4>Elsewhere</h4>
        <ul>
          <li><a href="https://github.com/damarbob/HyperCMS">Source on GitHub</a></li>
          <li><a href="mailto:hyper.cms@outlook.com">hyper.cms@outlook.com</a></li>
          <li><a href="/about">License and contact</a></li>
        </ul>
      </div>
    </div>
    <div class="foot-fine">&copy; 2025 PT. Konstelasi Teknologi Internasional. Released under the Apache License, Version 2.0. This site is made with the Pages module of HyperCMS.</div>
  </div>
</footer>
HTML,

    'settings' => [
        'description' => 'HyperCMS is an open source content management system built on PHP 8 and CodeIgniter 4. You describe content as models and fields, and the entry form and the token API follow from that description.',
        'meta'        => [
            ['name' => 'author', 'content' => 'PT. Konstelasi Teknologi Internasional'],
            ['name' => 'theme-color', 'content' => '#f6f6f6'],
        ],
    ],
];
