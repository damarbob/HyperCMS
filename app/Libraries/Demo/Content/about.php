<?php

return [
    'title' => 'About',
    'url'   => 'about',
    'html'  => <<<'HTML'
<main id="main" data-page="about">
  <section class="opening">
    <div class="wrap split s48">
      <div>
        <h1>Open source, from Konstelasi</h1>
      </div>
      <div>
        <p class="lead">We make HyperCMS at PT. Konstelasi Teknologi Internasional, and we release it under the Apache License, Version 2.0. You may use it, change it and ship it, under the terms of that license.</p>
        <p>The code is on GitHub. It is built on PHP 8 and CodeIgniter 4, and its data engine, StarDust, is a separate package that we also make.</p>
      </div>
    </div>
  </section>

  <section class="tight">
    <div class="wrap">
      <dl class="ledger">
        <div><dt>Source</dt><dd><p><a href="https://github.com/damarbob/HyperCMS">github.com/damarbob/HyperCMS</a></p></dd></div>
        <div><dt>Write to us</dt><dd><p>For a contribution, a donation, a question or a security issue, write to <a href="mailto:hyper.cms@outlook.com">hyper.cms@outlook.com</a>.</p></dd></div>
        <div><dt>This site</dt><dd><p>Every page here is an entry of the page model of HyperCMS, drawn by the Pages module. The stylesheet is a file in the media library, and the header and the footer are entries of the part model.</p></dd></div>
      </dl>
    </div>
  </section>
</main>
HTML,
];
