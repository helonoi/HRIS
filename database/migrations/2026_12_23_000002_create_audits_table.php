<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hanya bisa ditambah: trigger menolak UPDATE dan DELETE.
     */
    public function up(): void
    {
        Schema::create('audits', function (Blueprint $table) {
            $table->id();
            // Sengaja tanpa foreign key: pengguna tetap bisa dihapus, dan catatannya tetap ada dengan id lama.
            $table->text('user_type')->nullable();
            $table->bigInteger('user_id')->nullable();
            $table->text('event');
            $table->text('auditable_type');
            $table->bigInteger('auditable_id');
            // jsonb, bukan json: urutan kuncinya diseragamkan, jadi tidak menunjukkan kolom mana yang diisi.
            $table->jsonb('old_values');
            $table->jsonb('new_values');
            $table->ipAddress()->nullable();
            // Pola route atau nama perintah artisan. Belum diisi, dikerjakan di #55.
            $table->text('context')->nullable();
            $table->timestampsTz();

            $table->index(['auditable_type', 'auditable_id']);
        });

        // NIK dan nomor KK terdiri dari 16 digit, jadi tidak pernah bisa tersimpan sebagai id.
        DB::statement('ALTER TABLE audits
            ADD CONSTRAINT audits_user_id_check CHECK (user_id BETWEEN 1 AND 999999999999),
            ADD CONSTRAINT audits_auditable_id_check CHECK (auditable_id BETWEEN 1 AND 999999999999)');

        // OR REPLACE, karena migrate:fresh menghapus tabel dan trigger tetapi meninggalkan fungsinya.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION audits_append_only() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'audits hanya bisa ditambah, % ditolak', TG_OP;
            END
            $$
            SQL);

        // Per perintah, bukan per baris, supaya perintah yang tidak mengenai satu baris pun ikut ditolak.
        DB::statement('CREATE TRIGGER audits_append_only BEFORE UPDATE OR DELETE ON audits
            FOR EACH STATEMENT EXECUTE FUNCTION audits_append_only()');
    }

    public function down(): void
    {
        // Trigger ikut terhapus bersama tabelnya, tetapi fungsinya tidak.
        Schema::dropIfExists('audits');
        DB::statement('DROP FUNCTION IF EXISTS audits_append_only()');
    }
};
