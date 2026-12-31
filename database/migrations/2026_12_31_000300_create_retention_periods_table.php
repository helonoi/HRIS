<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Masa simpan tiap jenis data. Hanya bisa ditambah: salah ketik diperbaiki dengan baris baru. Yang berlaku adalah
     * baris dengan tanggal berlaku terbesar yang tidak melewati hari ini di WIB, lalu id terbesar.
     */
    public function up(): void
    {
        Schema::create('retention_periods', function (Blueprint $table) {
            $table->id();
            // Kodenya tidak dibatasi CHECK, supaya jenis data baru tidak butuh migrasi.
            $table->text('data_type');
            $table->integer('months');
            $table->date('effective_from');
            $table->text('policy_reference');
            // Sengaja tanpa foreign key: pengguna tetap bisa dihapus, dan barisnya tetap ada dengan id lama.
            $table->bigInteger('recorder_id');
            $table->timestampTz('created_at');
        });

        // Batas id pencatat: NIK dan nomor KK terdiri dari 16 digit, jadi tidak pernah bisa tersimpan di sana.
        DB::statement('ALTER TABLE retention_periods
            ADD CONSTRAINT retention_periods_months_check CHECK (months > 0),
            ADD CONSTRAINT retention_periods_recorder_id_check CHECK (recorder_id BETWEEN 1 AND 999999999999)');

        // OR REPLACE, karena migrate:fresh menghapus tabel dan trigger tetapi meninggalkan fungsinya.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION retention_periods_append_only() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'retention_periods hanya bisa ditambah, % ditolak', TG_OP;
            END
            $$
            SQL);

        // Per perintah, karena TRUNCATE tidak menjalankan trigger per baris.
        DB::statement('CREATE TRIGGER retention_periods_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON retention_periods
            FOR EACH STATEMENT EXECUTE FUNCTION retention_periods_append_only()');
    }

    public function down(): void
    {
        // Trigger ikut terhapus bersama tabelnya, tetapi fungsinya tidak.
        Schema::dropIfExists('retention_periods');
        DB::statement('DROP FUNCTION IF EXISTS retention_periods_append_only()');
    }
};
