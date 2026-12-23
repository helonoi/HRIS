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
        Schema::create('access_logs', function (Blueprint $table) {
            $table->id();
            // Pengguna yang punya catatan tidak bisa dihapus. Aksi yang mengubah baris (cascade, set null) ditolak trigger.
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->text('action');
            $table->text('subject_type');
            $table->bigInteger('subject_id')->nullable();
            $table->ipAddress()->nullable();
            $table->text('user_agent')->nullable();
            $table->timestampTz('created_at');
        });

        // NIK dan nomor KK terdiri dari 16 digit, jadi tidak pernah bisa tersimpan sebagai id.
        DB::statement('ALTER TABLE access_logs
            ADD CONSTRAINT access_logs_subject_id_check CHECK (subject_id BETWEEN 1 AND 999999999999)');

        // OR REPLACE, karena migrate:fresh menghapus tabel dan trigger tetapi meninggalkan fungsinya.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION access_logs_append_only() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'access_logs hanya bisa ditambah, % ditolak', TG_OP;
            END
            $$
            SQL);

        // Per perintah, bukan per baris, supaya perintah yang tidak mengenai satu baris pun ikut ditolak.
        DB::statement('CREATE TRIGGER access_logs_append_only BEFORE UPDATE OR DELETE ON access_logs
            FOR EACH STATEMENT EXECUTE FUNCTION access_logs_append_only()');
    }

    public function down(): void
    {
        // Trigger ikut terhapus bersama tabelnya, tetapi fungsinya tidak.
        Schema::dropIfExists('access_logs');
        DB::statement('DROP FUNCTION IF EXISTS access_logs_append_only()');
    }
};
