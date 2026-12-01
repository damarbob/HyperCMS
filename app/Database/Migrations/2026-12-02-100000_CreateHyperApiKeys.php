<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The delivery keys of the content API. A key is for a site or an app that reads published content, so it belongs to
 * nobody and is limited to the models it lists. Only the SHA-256 hash of a key is kept, and the first characters stay
 * readable as `prefix` so a person can tell the keys apart.
 *
 * `model_ids` is a JSON list of model ids, or null for every model. `scopes` is a JSON list of `content.read` and
 * `content.preview`.
 */
class CreateHyperApiKeys extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'           => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'name'         => ['type' => 'VARCHAR', 'constraint' => 100],
            'key_hash'     => ['type' => 'CHAR', 'constraint' => 64],
            'prefix'       => ['type' => 'VARCHAR', 'constraint' => 16],
            'model_ids'    => ['type' => 'TEXT', 'null' => true],
            'scopes'       => ['type' => 'VARCHAR', 'constraint' => 255],
            'expires_at'   => ['type' => 'DATETIME', 'null' => true],
            'last_used_at' => ['type' => 'DATETIME', 'null' => true],
            'revoked_at'   => ['type' => 'DATETIME', 'null' => true],
            'creator_id'   => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'created_at'   => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('key_hash');
        $this->forge->createTable('hyper_api_keys', true, [
            'ENGINE'  => 'InnoDB',
            'CHARSET' => 'utf8mb4',
            'COLLATE' => 'utf8mb4_bin',
        ]);
    }

    public function down(): void
    {
        $this->forge->dropTable('hyper_api_keys', true);
    }
}
