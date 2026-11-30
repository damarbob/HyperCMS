<?php

return [
    'title' => 'How it works',
    'url'   => 'how-it-works',
    'html'  => <<<'HTML'
<main id="main" data-page="how-it-works">
  <section class="opening">
    <div class="wrap split s57">
      <div>
        <h1>What happens when you save an entry</h1>
        <p class="lead">Two layers share the work. HyperCMS keeps the models, the entries and every version of them. StarDust, the data engine, keeps the current fields of each live entry and answers the sorts and filters.</p>
      </div>
      <svg class="diagram" viewBox="0 0 520 320" role="img" aria-label="HyperCMS keeps the models, entries and versions, and StarDust keeps the current fields. Both sit in one database. A write goes to HyperCMS first, then to StarDust, and the StarDust id comes back to HyperCMS.">
        <rect class="box" x="10" y="10" width="210" height="190" rx="10"/>
        <rect class="box" x="300" y="10" width="210" height="190" rx="10"/>
        <rect class="box" x="10" y="250" width="500" height="60" rx="10"/>
        <path class="line" d="M115 200V250M405 200V250"/>
        <text class="name" x="26" y="42">HyperCMS</text>
        <text x="26" y="76">hyper_models</text>
        <text x="26" y="98">hyper_entries</text>
        <text x="26" y="120">hyper_entry_revisions</text>
        <text class="dim" x="26" y="146">every version is kept</text>
        <text class="step" x="26" y="182">1 written first</text>
        <text class="name" x="316" y="42">StarDust</text>
        <text x="316" y="76">sd_ tables</text>
        <text x="316" y="98">current fields</text>
        <text x="316" y="120">filterable indexes</text>
        <text class="dim" x="316" y="146">sorts and filters</text>
        <path class="key" d="M220 92H292"/><polygon class="head" points="298,92 290,88 290,96"/>
        <text class="step" x="232" y="82">2 fields</text>
        <path class="key" d="M298 146H226"/><polygon class="head" points="220,146 228,142 228,150"/>
        <text class="step" x="232" y="168">3 id</text>
        <text class="name" x="26" y="274">One database</text>
        <text class="dim" x="26" y="296">MySQL 8.0.13 or newer, or MariaDB 10.11 or newer</text>
      </svg>
    </div>
  </section>

  <section style="padding-top:32px">
    <div class="wrap" style="max-width:920px">
      <ol class="trace">
        <li>
          <h2>You define a model</h2>
          <p>A model is a row in <code>hyper_models</code>. Its fields are a JSON list kept in the row, and every change to the model is also written as a version in <code>hyper_model_revisions</code>. The first time a model is used, it is registered with StarDust, and <code>sd_model_id</code> remembers the link.</p>
          <div class="scroll">
            <table class="grid data">
              <thead><tr><th>id</th><th>sd_model_id</th><th>name</th><th>label_field</th><th>group</th></tr></thead>
              <tbody><tr><td>1</td><td>1</td><td>Article</td><td>title</td><td>Content</td></tr></tbody>
            </table>
          </div>
        </li>
        <li>
          <h2>You write an entry</h2>
          <p>The entry form is drawn from the fields of the model, one input per field. When you save, the values are checked by the type of each field. A number field refuses text, and a file field refuses the id of a file that is not in the library.</p>
          <div class="scroll">
            <table class="grid data">
              <thead><tr><th>id</th><th>model_id</th><th>sd_entry_id</th><th>current_revision_id</th><th>creator_id</th></tr></thead>
              <tbody><tr><td>12</td><td>1</td><td>31</td><td>40</td><td>1</td></tr></tbody>
            </table>
          </div>
        </li>
        <li>
          <h2>The write goes in three steps</h2>
          <p>PHP talks to MySQL through two different connections, one for CodeIgniter and one for StarDust, and they cannot share a transaction. So a write always runs in the same order, which leaves a state that can be repaired if the process dies in the middle.</p>
          <ol style="padding-left:1.2em">
            <li>HyperCMS writes its own rows in one transaction. The new values wait in the version row.</li>
            <li>StarDust stores the fields.</li>
            <li>HyperCMS records the StarDust id, clears the waiting values, and raises a write number.</li>
          </ol>
          <p>A row left without a StarDust id is a write that did not finish. <code>php spark hyper:repair</code>, and the scheduled <code>hyper:tick</code>, finish it.</p>
        </li>
        <li>
          <h2>Everything reads from the same place</h2>
          <p>The admin lists, the token API and the pages of the site all read the saved state. The write number from step 3 is what keeps them honest. A public page is kept in the cache under that number, so a saved change shows on the next visit, and a page that did not change is built only once.</p>
          <p><a href="/features">See the list of features</a></p>
        </li>
      </ol>
    </div>
  </section>
</main>
HTML,
];
