<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The words that stand in for a picture, for someone who cannot see it. A page that shows a file of the library can use
 * them as the picture's alt text. It is empty until someone writes it.
 */
class AddAltToHyperFiles extends Migration
{
    public function up(): void
    {
        if ($this->db->fieldExists('alt', 'hyper_files')) {
            return;
        }

        $this->forge->addColumn('hyper_files', [
            'alt' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true, 'after' => 'name'],
        ]);
    }

    public function down(): void
    {
        if ($this->db->fieldExists('alt', 'hyper_files')) {
            $this->forge->dropColumn('hyper_files', 'alt');
        }
    }
}
