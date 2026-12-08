<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = true;

    protected $connection = 'stress';

    public function up(): void
    {
        $connection = Schema::connection('stress')->getConnection();

        if ($connection->getDriverName() !== 'sqlite') {
            return;
        }

        $connection->statement(
            "CREATE VIRTUAL TABLE IF NOT EXISTS stress_shipments_fts USING fts5(
                reference_code,
                content='stress_shipments',
                content_rowid='id',
                tokenize='trigram'
            )",
        );

        $connection->statement(
            'CREATE TRIGGER IF NOT EXISTS stress_shipments_fts_ai
            AFTER INSERT ON stress_shipments
            BEGIN
                INSERT INTO stress_shipments_fts(rowid, reference_code)
                VALUES (new.id, new.reference_code);
            END',
        );

        $connection->statement(
            "CREATE TRIGGER IF NOT EXISTS stress_shipments_fts_ad
            AFTER DELETE ON stress_shipments
            BEGIN
                INSERT INTO stress_shipments_fts(stress_shipments_fts, rowid, reference_code)
                VALUES ('delete', old.id, old.reference_code);
            END",
        );

        $connection->statement(
            "CREATE TRIGGER IF NOT EXISTS stress_shipments_fts_au
            AFTER UPDATE OF reference_code ON stress_shipments
            BEGIN
                INSERT INTO stress_shipments_fts(stress_shipments_fts, rowid, reference_code)
                VALUES ('delete', old.id, old.reference_code);
                INSERT INTO stress_shipments_fts(rowid, reference_code)
                VALUES (new.id, new.reference_code);
            END",
        );

        if ($connection->table('stress_shipments')->exists()) {
            $connection->statement("INSERT INTO stress_shipments_fts(stress_shipments_fts) VALUES('rebuild')");
        }
    }

    public function down(): void
    {
        $connection = Schema::connection('stress')->getConnection();

        if ($connection->getDriverName() !== 'sqlite') {
            return;
        }

        $connection->statement('DROP TRIGGER IF EXISTS stress_shipments_fts_au');
        $connection->statement('DROP TRIGGER IF EXISTS stress_shipments_fts_ad');
        $connection->statement('DROP TRIGGER IF EXISTS stress_shipments_fts_ai');
        $connection->statement('DROP TABLE IF EXISTS stress_shipments_fts');
    }
};
