<?php

return [
    'title' => 'Features',
    'url'   => 'features',
    'html'  => <<<'HTML'
<main id="main" data-page="features">
  <section class="opening">
    <div class="wrap">
      <h1 style="max-width:11em">What HyperCMS does today</h1>
      <p class="lead">This is the list of what works in the current code, with the names you will meet in the admin.</p>
    </div>
  </section>

  <section style="padding-top:24px">
    <div class="wrap with-toc">
      <nav class="toc">
        <div class="t">On this page</div>
        <a href="#models">Models and fields</a>
        <a href="#entries">Entries and versions</a>
        <a href="#filter">Finding entries quickly</a>
        <a href="#media">The media library</a>
        <a href="#roles">Roles and abilities</a>
        <a href="#api">The token API</a>
        <a href="#background">Background work</a>
      </nav>

      <div class="article">
        <section id="models">
          <h2>Models and fields</h2>
          <p>A model has a name, a group it is listed under in the menu, an icon, and the field whose value names each entry in a list. Its fields are the part that matters. Each one has an id, a label, a type, and optional help text that shows under the input.</p>
          <p>The types are text, long text, rich text, number, date and time, choice, yes or no, color, file, relation and code. A field can be required. A choice can be shown as a select list or as radio buttons. A file field can be limited to pictures, video, audio or documents, and can hold one file or several.</p>
          <p>Changing a model saves a new version of the model too, so the earlier shape is not lost.</p>
        </section>

        <section id="entries">
          <h2>Entries and versions</h2>
          <p>An entry is one record of a model. Every save writes a new version, and the older versions stay readable. Deleting an entry moves it to the trash first, from where it can be restored, and it is removed for good only when the trash is emptied.</p>
          <div class="note"><p>When two people open the same entry, the second save is checked against the version the person started from. If the entry has changed since, the save is refused and nothing is overwritten.</p></div>
        </section>

        <section id="filter">
          <h2>Finding entries quickly</h2>
          <p>A field whose definition says <code>"filterable": true</code> is indexed by StarDust, the data engine under HyperCMS. A list of entries then sorts on that field quickly, and the token API can sort and filter on it.</p>
          <p>Indexing runs in the background, so it needs the scheduled command described below. When you mark a field filterable on a model that already has entries, the values of that field are cleaned first, so the index starts with them. For a model of more than 2000 entries, run <code>php spark hyper:normalize</code> with the model id instead. The same command repairs entries later.</p>
        </section>

        <section id="media">
          <h2>The media library</h2>
          <p>The library keeps files outside the public folder, in <code>writable/uploads</code> unless you set another place. Each file is a row in <code>hyper_files</code> and is known by its id, so a link to <code>/media/12/logo.png</code> survives a rename or a move into another folder.</p>
          <ul>
            <li>With the GD extension, the library makes a small copy of a large picture the first time it is shown, and keeps it in <code>writable/cache/thumbs</code>.</li>
            <li>Alt text is edited in the library and put on the pictures you insert into a page.</li>
            <li>The size limit is whatever PHP allows, or a number of bytes you set in <code>.env</code> as <code>media.maxUploadBytes</code>.</li>
            <li>A name that a server could run as code is refused at upload.</li>
          </ul>
        </section>

        <section id="roles">
          <h2>Roles and abilities</h2>
          <p>A role is a name with two lists. The first holds global abilities, such as managing pages or the media library. The second holds, for each model, which of the five actions on entries the role may take, which are read, create, update, delete and history. The <code>superadmin</code> role is locked and has everything.</p>
          <p>A person can hand out only what they hold themselves. Someone who may assign roles cannot give a role more power than their own.</p>
        </section>

        <section id="api">
          <h2>The token API</h2>
          <p>Log in through <code>POST /api/v1/auth/login</code> to get an access token, or make one on the Access tokens screen of the admin. A token has the scopes you choose, <code>entries.read</code> and <code>models.read</code>, lasts 30 days, and is shown once. Send it as a bearer token.</p>
<pre class="code"><span class="c"># up to 10 entries of model 1 whose title starts with Open, sorted by title</span>
curl "https://example.com/api/v1/entries-resource?model_id=1&amp;limit=10&amp;sort=field:title&amp;filter[title][prefix]=Open" \
  -H "Authorization: Bearer YOUR_TOKEN"</pre>
          <p>The operators for a filter are <code>eq</code>, <code>neq</code>, <code>lt</code>, <code>lte</code>, <code>gt</code>, <code>gte</code>, <code>prefix</code> and <code>in</code>.</p>
          <div class="note"><p>Values come back as stored, without HTML escaping. A site that prints them must escape them first.</p></div>
        </section>

        <section id="background">
          <h2>Background work</h2>
          <p>StarDust finishes some work after a request ends, such as indexing a filterable field or deleting a purged model, and HyperCMS finishes writes that a crash left halfway. One command does both, and you schedule it to run every minute.</p>
<pre class="code">* * * * * cd /path/to/hypercms &amp;&amp; php spark hyper:tick</pre>
          <p>With Docker, the <code>tick</code> service runs it. On a host with no cron line, the <a href="/get-started">install guide</a> shows how to have a web address fetched every minute instead.</p>
        </section>
      </div>
    </div>
  </section>
</main>
HTML,
];
