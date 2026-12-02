<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Gives the new ability to use unfiltered HTML to every role that may manage pages, so that a site keeps working as it did.
 * Until now anyone who could save a page could put a script on it. A role that cannot manage pages gets nothing.
 */
class GrantUnfilteredHtml extends Migration
{
    public function up(): void
    {
        $table = $this->db->prefixTable('hyper_role_abilities');
        $this->db->query("INSERT IGNORE INTO {$table} (role, ability) SELECT role, ? FROM {$table} WHERE ability = ?", ['html.unfiltered', 'pages.manage']);
    }

    public function down(): void
    {
        $this->db->table('hyper_role_abilities')->where('ability', 'html.unfiltered')->delete();
    }
}
