<?php

namespace App\Database\Migrations;

use App\Data\ModelHandle;
use CodeIgniter\Database\Migration;

/**
 * A short readable name for each model (`articles` for model 3) and the id of the text field that names an entry in a
 * URL. Both are empty until a model is saved or backfilled here. Every model that exists gets a handle from its name,
 * with a number after it when two names give the same one.
 */
class AddHandleToHyperModels extends Migration
{
    public function up(): void
    {
        if (! $this->db->fieldExists('handle', 'hyper_models')) {
            $this->forge->addColumn('hyper_models', [
                'handle' => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true, 'after' => 'name'],
            ]);
        }

        if (! $this->db->fieldExists('slug_field', 'hyper_models')) {
            $this->forge->addColumn('hyper_models', [
                'slug_field' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true, 'after' => 'label_field'],
            ]);
        }

        ModelHandle::backfill($this->db);

        $table = $this->db->prefixTable('hyper_models');
        $index = $this->db->query('SHOW INDEX FROM ' . $table . ' WHERE Key_name = ?', ['hyper_models_handle'])->getNumRows();
        if ($index === 0) {
            $this->db->query('ALTER TABLE ' . $table . ' ADD UNIQUE KEY hyper_models_handle (handle)');
        }
    }

    public function down(): void
    {
        foreach (['slug_field', 'handle'] as $column) {
            if ($this->db->fieldExists($column, 'hyper_models')) {
                $this->forge->dropColumn('hyper_models', $column);
            }
        }
    }
}
