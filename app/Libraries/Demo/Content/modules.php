<?php

/**
 * The modules page. It needs the id of the Module model, which the meta tag of the page names.
 */
return static function (int $moduleModel): array {
    $html = <<<'HTML'
<main id="main" data-page="modules">
  @@META@@
  <section class="opening" style="padding-bottom:16px">
    <div class="wrap">
      <h1 style="max-width:12em">The core stays small, the rest is modules</h1>
      <p class="lead">A module is a folder under <code>modules/</code>. The core calls the methods of its <code>Module</code> class and nothing else of it. Three are on by default and two more are there to switch on.</p>
    </div>
  </section>

  <section style="padding-top:24px">
    <div class="wrap">
      <div class="mod">
        <div><h3>Users</h3><div class="tag on">on by default</div></div>
        <div>
          <p>The screens for people and roles. Make a user, ban one, give or take a role, and set what each role may do. A role cannot be given more power than the person handing it out holds.</p>
          <p>If the last superadmin password is lost, <code>php spark hyper:user</code> makes a user or resets a password from the command line.</p>
        </div>
        <div class="side"><b>Where</b>The Users and Roles screens of the admin.</div>
      </div>

      <div class="mod">
        <div><h3>Media</h3><div class="tag on">on by default</div></div>
        <div>
          <p>The library of files, in folders, with a picker that any file field and the page editor can open. Files are stored outside the public folder and served by id, so a rename keeps every link.</p>
        </div>
        <div class="side"><b>Needs</b>The ability <code>media.manage</code> to upload and organise files.</div>
      </div>

      <div class="mod">
        <div><h3>Pages</h3><div class="tag on">on by default</div></div>
        <div>
          <p>Pages for visitors, made in a visual editor and kept as entries. It uses three models that you choose on its settings screen, or make from there with one button. One holds the pages, one holds the headers and footers they choose from, and one lists the scripts and styles every page loads. The same screen sets the home page and the meta tags of the whole site.</p>
          <p>A meta tag in a page can ask for a field of some entry, taking the value to look for from the address of the request. This page does it, so <code>/modules?name=Media</code> carries the summary of the Media module in its head.</p>
        </div>
        <div class="side"><b>Needs</b>The ability <code>pages.manage</code>, and <code>entries.update</code> on the page model to save from the editor. Scripts and other code in a page, and the head code of the site, need <code>html.unfiltered</code>. Without it they are removed when a page is saved.</div>
      </div>

      <div class="mod">
        <div><h3>Voltic AI</h3><div class="tag">off by default</div></div>
        <div>
          <p>An assistant in a chat that can propose an action, such as making a model or an entry. A proposed action runs only when the person confirms it, and then under their own abilities, as if they had used the screens themselves.</p>
          <p>It sends the models and entries that the signed in person may read to the AI service of the site, and nothing else.</p>
        </div>
        <div class="side"><b>Switch on</b>Name <code>Voltic</code> in <code>hyper.activeModules</code> in <code>.env</code>.</div>
      </div>

      <div class="mod" style="border-bottom:1px solid var(--border-bright)">
        <div><h3>Data Comparison</h3><div class="tag">off by default</div></div>
        <div>
          <p>A table that sets entries side by side, one column for each entry and one row for each field. Its data can come from this site or from another one, given by its address.</p>
        </div>
        <div class="side"><b>Switch on</b>Name <code>DataComparison</code> in <code>hyper.activeModules</code>.</div>
      </div>
    </div>
  </section>

  <section class="raised">
    <div class="wrap split s48">
      <div>
        <h2>Write your own</h2>
        <p>A module says what it adds by overriding methods, and the core asks for each of them. The contract lists what a module may use. Anything outside it can change without notice.</p>
        <table class="grid" style="margin-top:20px">
          <thead><tr><th>A module can</th><th>Through</th></tr></thead>
          <tbody>
            <tr><td>Add abilities</td><td><code>abilities()</code></td></tr>
            <tr><td>Add admin pages and a menu entry</td><td><code>routes()</code>, <code>menu()</code></td></tr>
            <tr><td>Add pages for visitors</td><td><code>$routes-&gt;site()</code></td></tr>
            <tr><td>Add a settings screen</td><td><code>settings()</code></td></tr>
            <tr><td>Add a field type</td><td><code>fieldTypes()</code></td></tr>
            <tr><td>Declare the models it needs</td><td><code>blueprints()</code></td></tr>
          </tbody>
        </table>
      </div>
      <div>
<pre class="code"><span class="k">namespace</span> Shop;

<span class="k">final class</span> Module <span class="k">extends</span> BaseModule
{
    <span class="k">public function</span> title(): string
    {
        <span class="k">return</span> lang(<span class="s">'Shop.moduleName'</span>);
    }

    <span class="k">public function</span> abilities(): array
    {
        <span class="k">return</span> [<span class="k">new</span> Ability(<span class="s">'shop.refund'</span>, lang(<span class="s">'Shop.refund'</span>), lang(<span class="s">'Shop.refundText'</span>))];
    }

    <span class="k">public function</span> routes(ModuleRoutes $routes): void
    {
        $routes-&gt;admin(<span class="s">'shop.refund'</span>, <span class="k">static function</span> ($routes) {
            $routes-&gt;get(<span class="s">'shop'</span>, <span class="s">'Orders::index'</span>);
        });
    }
}</pre>
      </div>
    </div>
  </section>
</main>
HTML;

    $meta = '<meta name="twitter:description" content="The modules of HyperCMS." data-hyper-query-model-id="' . $moduleModel . '" data-hyper-query-find-field="name" data-hyper-query-find-value="{uri-query-param}" data-hyper-query-return-field="summary">';

    return ['title' => 'Modules', 'url' => 'modules', 'html' => str_replace('@@META@@', $meta, $html)];
};
