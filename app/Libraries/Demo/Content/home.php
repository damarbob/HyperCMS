<?php

return [
    'title' => 'HyperCMS',
    'url'   => 'home',
    'html'  => <<<'HTML'
<main id="main" data-page="home">
  <section class="opening">
    <div class="wrap split s75">
      <div>
        <h1>Draw the shape of your content once.</h1>
        <p class="lead">In HyperCMS you describe a kind of content as a model with fields. The entry form, the lists, the token API and the version history are built from that description, so there is no form to code and no table to design.</p>
        <div class="links">
          <a href="/how-it-works">See how a model becomes screens</a>
          <a href="/get-started">Install it</a>
          <a href="https://github.com/damarbob/HyperCMS">Read the source</a>
        </div>
      </div>
      <div class="sheet">
        <div class="cap"><span>model</span><span>Article</span></div>
<pre><span class="c">id         type       filterable</span>
title      text       yes
summary    longtext
cover      file
body       richtext</pre>
        <div class="sep"></div>
        <div class="cap"><span>entry</span><span>#12 of Article</span></div>
<pre>{
  <span class="k">"title"</span>:   <span class="s">"Opening day"</span>,
  <span class="k">"summary"</span>: <span class="s">"We open the doors on Monday."</span>,
  <span class="k">"cover"</span>:   31,
  <span class="k">"body"</span>:    <span class="s">"&lt;p&gt;Come early.&lt;/p&gt;"</span>
}</pre>
      </div>
    </div>
  </section>

  <section class="raised">
    <div class="wrap split s48">
      <div>
        <h2>A model is a list of fields. Each field becomes an input.</h2>
        <p>The type of a field decides what the person sees when they write an entry, and what is kept. A type can also add settings, such as which kind of file a file field accepts.</p>
      </div>
      <div class="scroll">
        <table class="grid keys">
          <thead><tr><th>Type</th><th>What the person sees</th><th>What is kept</th></tr></thead>
          <tbody>
            <tr><td>text</td><td>A one line box</td><td>The text</td></tr>
            <tr><td>richtext</td><td>A rich text editor</td><td>The text as HTML</td></tr>
            <tr><td>file</td><td>A button that opens the media library</td><td>The id of the file, so a rename never breaks the link</td></tr>
            <tr><td>choice</td><td>A select list or radio buttons</td><td>The value that was chosen</td></tr>
            <tr><td>relation</td><td>A picker for an entry of another model</td><td>The id of that entry</td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </section>

  <section>
    <div class="wrap">
      <h2 style="max-width:14em">What comes with a model</h2>
      <dl class="ledger" style="margin-top:32px">
        <div><dt>Entries and versions</dt><dd><p>Every save of an entry is kept as a version. Saving over a version that someone else has already replaced is refused, so two people editing the same entry do not silently overwrite each other.</p></dd></div>
        <div><dt>A media library</dt><dd><p>Files live outside the public folder and are known by id. Alt text is kept with the file and goes onto the pictures you insert into a page.</p></dd></div>
        <div><dt>Roles</dt><dd><p>A role holds global abilities, such as managing pages, and the actions it may take on each model. The superadmin role holds everything.</p></dd></div>
        <div><dt>A token API</dt><dd><p>Log in once, get an access token that lasts 30 days, and read entries over HTTP. A field marked filterable can be sorted on and filtered by in the query.</p></dd></div>
        <div><dt>Modules</dt><dd><p>A folder under <code>modules/</code> can add screens, abilities, field types and pages without changing the core. The users screen, the media library and the page editor are modules.</p></dd></div>
      </dl>
    </div>
  </section>

  <section class="raised">
    <div class="wrap split s57">
      <div>
        <h2>This site is an entry in its own database</h2>
        <p>The pages you are reading were made with the Paging System, a module of HyperCMS. A page is an entry of a model. One field, the hook, says where the entry is drawn, and another holds its address.</p>
        <p>An entry whose hook is <code>frontend:main</code> becomes a page at its address. The header and the footer are entries too, with hooks that draw them above and below every page. The visual editor opens any of them.</p>
        <p><a href="/modules">More about the modules</a></p>
      </div>
      <div class="scroll">
        <table class="grid data">
          <thead><tr><th>hyper_title</th><th>hyper_page_hook_id</th><th>hyper_page_url</th></tr></thead>
          <tbody>
            <tr><td>Site header</td><td>frontend:header</td><td></td></tr>
            <tr><td>HyperCMS</td><td>frontend:main</td><td>home</td></tr>
            <tr><td>Features</td><td>frontend:main</td><td>features</td></tr>
            <tr><td>Site footer</td><td>frontend:footer</td><td></td></tr>
          </tbody>
        </table>
        <p class="small" style="margin-top:14px">The address <code>/</code> shows the page whose address is <code>home</code>. Any other address that no route of the application takes is looked up the same way.</p>
      </div>
    </div>
  </section>

  <section class="closing">
    <div class="wrap">
      <h2 class="statement">Three commands on a server with a shell, and a browser on one without.</h2>
      <div class="split s57" style="margin-top:2.5rem">
        <p class="dim">HyperCMS needs PHP 8.1 or newer, and MySQL 8.0.13 or newer or MariaDB 10.11 or newer. On a host without a shell, an install page does the work in the browser.</p>
        <div>
          <pre class="code"><span class="c"># set the database in .env after the first command</span>
cp env .env
composer install
php spark hyper:setup</pre>
          <a class="go" href="/get-started">Read the install guide</a>
        </div>
      </div>
    </div>
  </section>
</main>
HTML,
];
