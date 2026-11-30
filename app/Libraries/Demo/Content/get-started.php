<?php

return [
    'title' => 'Get started',
    'url'   => 'get-started',
    'html'  => <<<'HTML'
<main id="main" data-page="get-started">
  <section class="opening" style="padding-bottom:24px">
    <div class="wrap">
      <h1>Get it running</h1>
      <p class="lead">There are three ways in. On a hosting account with a file manager and no shell, you upload a zip and finish in the browser. With a shell, you run a command. With Docker, you start a compose file.</p>
    </div>
  </section>

  <section class="tight">
    <div class="wrap split s48">
      <div>
        <h2>What your server needs</h2>
        <p>The install page lists what is missing, so you can also open it first and read the list there. GD is recommended on top of this, so the media library can make small copies of large pictures.</p>
      </div>
      <div class="scroll">
        <table class="grid">
          <thead><tr><th>Needed</th><th>Why</th></tr></thead>
          <tbody>
            <tr><td>PHP 8.1 or newer, with <code>intl</code>, <code>mbstring</code>, <code>json</code>, <code>mysqli</code> and <code>pdo_mysql</code></td><td>The framework and the data engine use them</td></tr>
            <tr><td>MySQL 8.0.13 or newer, or MariaDB 10.11 or newer</td><td>StarDust refuses an older server</td></tr>
            <tr><td>One database and one database user</td><td>HyperCMS keeps all its data there</td></tr>
            <tr><td>A cron line, or a scheduled fetch of a web address, about once a minute</td><td>The background work needs a regular call</td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </section>

  <section class="raised">
    <div class="wrap split s57">
      <div>
        <h2>On shared hosting</h2>
        <p>Download the release zip from the release page. It already holds the PHP packages and the front end scripts, so nothing has to be installed on the host. Upload the folder, point the web root at <code>public/</code>, and open the site in a browser.</p>
        <p class="small">Make sure the hidden files <code>public/.htaccess</code> and <code>writable/.htaccess</code> are uploaded as well. FTP programs often hide them.</p>
      </div>
      <ol>
        <li>The page lists what the host lacks. Every line should show OK before you go on.</li>
        <li>Open <code>writable/install.key</code> in your file manager and paste what it holds. Only someone who can read the site's files can do this, which stops a stranger from setting up your site first.</li>
        <li>Fill in the database from your control panel. The page tries the connection and checks the server version.</li>
        <li>Check the site address, then make the first account. It becomes the superadmin.</li>
        <li>Say how the background work will run, and press Install now. The tables are made, and the page shows what to schedule, with your own address filled in.</li>
      </ol>
    </div>
  </section>

  <section>
    <div class="wrap split s75">
      <div>
        <h2>With a shell</h2>
        <p>Copy the <code>env</code> template to <code>.env</code> and set the database in it. Then install the packages and run the setup command, which checks the connection, runs the migrations, publishes the front end packages, and offers to start a development server.</p>
        <pre class="code">cp env .env
composer install
php spark hyper:setup</pre>
        <p>Setup asks whether to allow registration. Say yes only until your own account exists, then set <code>auth.allowRegistration = false</code> in <code>.env</code>.</p>
      </div>
      <div>
        <h2>With Docker</h2>
        <p>The compose file starts the application, a database, and a <code>tick</code> service that does the background work for you.</p>
        <pre class="code">docker compose up</pre>
        <p class="small">When an old database has not finished its upgrade, the web container stops at start and the tick service waits.</p>
      </div>
    </div>
  </section>

  <section>
    <div class="wrap split s48">
      <div>
        <h2>Upgrading</h2>
        <p>Earlier versions of HyperCMS kept their data layer inside the app, or used StarDust 0.2. This version runs on StarDust 0.3, so a database from an earlier version needs one conversion.</p>
      </div>
      <div>
        <ol>
          <li>Back up the database, and check that the backup restores.</li>
          <li>Deploy this version of the code and run <code>composer install</code>.</li>
          <li>See what the command would meet. Nothing is written.</li>
        </ol>
        <pre class="code">php spark hyper:upgrade --dry-run</pre>
        <ol start="4"><li>Run the upgrade. It asks you to type the database name before it starts.</li></ol>
        <pre class="code">php spark hyper:upgrade</pre>
        <p>The old tables are left as they are, and nothing drops them. On a host without a shell, the first visit after uploading the new files opens an upgrade page that does the same work in the browser.</p>
      </div>
    </div>
  </section>

  <section class="tight">
    <div class="wrap">
      <div class="narrow">
        <h2>Then schedule one command</h2>
        <p>Schedule it every minute. It finishes the indexing, the clean up after a deleted model, and any write that a crash left halfway.</p>
        <pre class="code">* * * * * cd /path/to/hypercms &amp;&amp; php spark hyper:tick</pre>
        <p>Do not also run StarDust's own daemons. This one command covers both.</p>
      </div>
    </div>
  </section>
</main>
HTML,
];
