<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Webhooks. A webhook is an address that is told when something changes, and a delivery is one notification for one webhook.
 * A save writes its deliveries as pending in the same request, and `hyper:tick` sends them, so a slow or dead receiver never
 * holds a save up. A delivery holds ids only, never the content of an entry, so a receiver learns that something changed and
 * asks the API for the rest with a key of its own.
 *
 * `events` is a JSON list of event names, or null for every event. The `secret` signs what is sent, so it is kept as it was
 * made and not as a hash.
 */
class CreateHyperWebhooks extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'             => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'name'           => ['type' => 'VARCHAR', 'constraint' => 100],
            'url'            => ['type' => 'VARCHAR', 'constraint' => 500],
            'secret'         => ['type' => 'VARCHAR', 'constraint' => 80],
            'events'         => ['type' => 'TEXT', 'null' => true],
            'active'         => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'creator_id'     => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'created_at'     => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('hyper_webhooks', true, ['ENGINE' => 'InnoDB', 'CHARSET' => 'utf8mb4', 'COLLATE' => 'utf8mb4_bin']);

        $this->forge->addField([
            'id'               => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'webhook_id'       => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'event'            => ['type' => 'VARCHAR', 'constraint' => 50],
            'payload'          => ['type' => 'TEXT'],
            'status'           => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'pending'],
            'attempts'         => ['type' => 'TINYINT', 'constraint' => 3, 'unsigned' => true, 'default' => 0],
            'next_attempt_at'  => ['type' => 'DATETIME', 'null' => true],
            'response_status'  => ['type' => 'SMALLINT', 'constraint' => 5, 'unsigned' => true, 'null' => true],
            'error'            => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'created_at'       => ['type' => 'DATETIME'],
            'delivered_at'     => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['status', 'next_attempt_at']);
        $this->forge->addKey(['webhook_id', 'id']);
        $this->forge->createTable('hyper_webhook_deliveries', true, ['ENGINE' => 'InnoDB', 'CHARSET' => 'utf8mb4', 'COLLATE' => 'utf8mb4_bin']);
    }

    public function down(): void
    {
        $this->forge->dropTable('hyper_webhook_deliveries', true);
        $this->forge->dropTable('hyper_webhooks', true);
    }
}
