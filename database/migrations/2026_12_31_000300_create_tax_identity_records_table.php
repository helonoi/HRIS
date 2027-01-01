<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Riwayat status identitas pajak karyawan. Hanya tanggal mulai, tanpa tanggal akhir: yang berlaku adalah baris yang
     * tidak dibatalkan dengan tanggal terbesar yang tidak melewati tanggal yang ditanyakan.
     */
    public function up(): void
    {
        Schema::create('tax_identity_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')
                ->constrained('employees', indexName: 'tax_identity_records_employee_id_foreign')->restrictOnDelete();
            $table->date('effective_from');
            $table->text('status');
            // Hari HR melihat buktinya, terpisah dari tanggal berlaku.
            $table->date('checked_on');
            // Sengaja tanpa foreign key: pengguna tetap bisa dihapus, dan barisnya tetap ada dengan id lama.
            $table->bigInteger('recorder_id');
            $table->timestampTz('voided_at')->nullable();
            $table->timestampTz('created_at');
        });

        // "Belum diperiksa" tidak ada di sini, karena artinya memang belum ada catatan.
        // Batas id pencatat: NIK dan nomor KK terdiri dari 16 digit, jadi tidak pernah bisa tersimpan di sana.
        // Hari pencatatannya dihitung di WIT, zona yang paling awal berganti hari, sama dengan RecordTaxIdentity.
        DB::statement("ALTER TABLE tax_identity_records
            ADD CONSTRAINT tax_identity_records_status_check
                CHECK (status IN ('registered_nik', 'own_npwp', 'no_valid_identity', 'foreign_tax_subject')),
            ADD CONSTRAINT tax_identity_records_recorder_id_check CHECK (recorder_id BETWEEN 1 AND 999999999999),
            ADD CONSTRAINT tax_identity_records_checked_on_check CHECK (checked_on <= (created_at AT TIME ZONE 'Asia/Jayapura')::date)");

        // Sekaligus index untuk membaca status menurut tanggal. Namanya dipakai RecordTaxIdentity untuk mengenali tanggal ganda.
        DB::statement('CREATE UNIQUE INDEX tax_identity_records_employee_id_effective_from_unique
            ON tax_identity_records (employee_id, effective_from) WHERE voided_at IS NULL');

        // OR REPLACE, karena migrate:fresh menghapus tabel dan trigger tetapi meninggalkan fungsinya.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION tax_identity_records_void_only() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.voided_at IS NULL AND NEW.voided_at IS NOT NULL
                    AND to_jsonb(NEW) - 'voided_at' = to_jsonb(OLD) - 'voided_at' THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'tax_identity_records hanya bisa dibatalkan, satu kali';
            END
            $$
            SQL);
        DB::statement('CREATE TRIGGER tax_identity_records_void_only BEFORE UPDATE ON tax_identity_records
            FOR EACH ROW EXECUTE FUNCTION tax_identity_records_void_only()');
        // Per perintah, karena TRUNCATE tidak menjalankan trigger per baris.
        DB::statement('CREATE TRIGGER tax_identity_records_keep_rows BEFORE DELETE OR TRUNCATE ON tax_identity_records
            FOR EACH STATEMENT EXECUTE FUNCTION tax_identity_records_void_only()');
    }

    public function down(): void
    {
        // Trigger ikut terhapus bersama tabelnya, tetapi fungsinya tidak.
        Schema::dropIfExists('tax_identity_records');
        DB::statement('DROP FUNCTION IF EXISTS tax_identity_records_void_only()');
    }
};
