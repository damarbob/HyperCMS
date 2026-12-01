<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Drafts. An entry has a `status`, `published` or `draft`, and `published_at` says when it was last published. A model opts in
 * with `has_drafts`, and only then can an entry of it be a draft. Every entry that exists counts as published, and so does
 * every entry of a model that does not keep drafts.
 */
class AddStatusToHyperEntries extends Migration
{
    public function up(): void
    {
        if (! $this->db->fieldExists('status', 'hyper_entries')) {
            $this->forge->addColumn('hyper_entries', [
                'status'       => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'published', 'null' => false],
                'published_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            // Entries that exist now were published when they were made.
            $this->db->query('UPDATE ' . $this->db->prefixTable('hyper_entries') . ' SET published_at = created_at WHERE published_at IS NULL');
        }

        if (! $this->db->fieldExists('has_drafts', 'hyper_models')) {
            $this->forge->addColumn('hyper_models', [
                'has_drafts' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'null' => false, 'after' => 'slug_field'],
            ]);
        }
    }

    public function down(): void
    {
        foreach (['status', 'published_at'] as $column) {
            if ($this->db->fieldExists($column, 'hyper_entries')) {
                $this->forge->dropColumn('hyper_entries', $column);
            }
        }
        if ($this->db->fieldExists('has_drafts', 'hyper_models')) {
            $this->forge->dropColumn('hyper_models', 'has_drafts');
        }
    }
}
