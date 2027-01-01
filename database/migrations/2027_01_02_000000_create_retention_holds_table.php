<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Penahanan data karyawan, supaya tidak ikut terhapus saat masa simpannya habis. Barisnya hanya bisa dilepas satu
     * kali. Catatannya sendiri juga punya masa simpan, yang dihitung sejak dilepas.
     */
    public function up(): void
    {
        Schema::create('retention_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->index()->constrained('employees')->restrictOnDelete();
            // Kosong berarti semua jenis data. Kodenya tidak dibatasi CHECK, supaya jenis data baru tidak butuh migrasi.
            $table->text('data_type')->nullable();
            $table->text('reason');
            // Index-nya tidak unik, karena satu perkara bisa menahan data beberapa orang.
            $table->text('case_number')->nullable();
            $table->text('case_number_index')->nullable();
            // Sengaja tanpa foreign key: pengguna tetap bisa dihapus, dan barisnya tetap ada dengan id lama.
            $table->bigInteger('placer_id');
            $table->timestampTz('created_at');
            $table->bigInteger('releaser_id')->nullable();
            $table->timestampTz('released_at')->nullable();
        });

        // CHECK pasangan dipisah, karena CHECK yang hasilnya NULL dianggap lulus. Batas id pengguna: NIK dan nomor KK
        // terdiri dari 16 digit, jadi tidak pernah bisa tersimpan di sana.
        DB::statement("ALTER TABLE retention_holds
            ADD CONSTRAINT retention_holds_data_type_check CHECK (data_type <> ''),
            ADD CONSTRAINT retention_holds_reason_check
                CHECK (reason IN ('industrial_dispute', 'court_case', 'government_inspection', 'employee_request')),
            ADD CONSTRAINT retention_holds_case_number_pair_check CHECK ((case_number IS NULL) = (case_number_index IS NULL)),
            ADD CONSTRAINT retention_holds_case_number_cipher_check CHECK (case_number ~ '^eyJpdiI6[A-Za-z0-9+/]+={0,2}$'),
            ADD CONSTRAINT retention_holds_case_number_index_check CHECK (case_number_index ~ '^[0-9a-f]{64}$'),
            ADD CONSTRAINT retention_holds_placer_id_check CHECK (placer_id BETWEEN 1 AND 999999999999),
            ADD CONSTRAINT retention_holds_releaser_id_check CHECK (releaser_id BETWEEN 1 AND 999999999999),
            ADD CONSTRAINT retention_holds_release_pair_check CHECK ((releaser_id IS NULL) = (released_at IS NULL)),
            ADD CONSTRAINT retention_holds_released_at_check CHECK (released_at >= created_at)");

        // Yang kedua dibutuhkan perintah ganti kunci. Trigger tidak bisa membedakannya dari mengganti nomornya, jadi itu
        // ditolak di model. Setiap syarat memakai IS NULL atau baris utuh sebagai jsonb, jadi hasilnya tidak pernah NULL.
        // OR REPLACE, karena migrate:fresh menghapus tabel dan trigger tetapi meninggalkan fungsinya.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION retention_holds_release_only() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                release_columns CONSTANT text[] := '{released_at,releaser_id}';
                case_number_columns CONSTANT text[] := '{case_number,case_number_index}';
            BEGIN
                IF OLD.released_at IS NULL AND OLD.releaser_id IS NULL AND NEW.released_at IS NOT NULL AND NEW.releaser_id IS NOT NULL
                    AND to_jsonb(NEW) - release_columns = to_jsonb(OLD) - release_columns THEN
                    RETURN NEW;
                END IF;
                IF OLD.case_number IS NOT NULL AND OLD.case_number_index IS NOT NULL
                    AND NEW.case_number IS NOT NULL AND NEW.case_number_index IS NOT NULL
                    AND to_jsonb(NEW) - case_number_columns = to_jsonb(OLD) - case_number_columns THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'retention_holds hanya bisa dilepas, satu kali';
            END
            $$
            SQL);
        DB::statement('CREATE TRIGGER retention_holds_release_only BEFORE UPDATE ON retention_holds
            FOR EACH ROW EXECUTE FUNCTION retention_holds_release_only()');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION retention_holds_keep_rows() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'retention_holds tidak bisa dihapus, % ditolak', TG_OP;
            END
            $$
            SQL);
        // Per perintah, karena TRUNCATE tidak menjalankan trigger per baris.
        DB::statement('CREATE TRIGGER retention_holds_keep_rows BEFORE DELETE OR TRUNCATE ON retention_holds
            FOR EACH STATEMENT EXECUTE FUNCTION retention_holds_keep_rows()');
    }

    public function down(): void
    {
        // Trigger ikut terhapus bersama tabelnya, tetapi fungsinya tidak.
        Schema::dropIfExists('retention_holds');
        DB::statement('DROP FUNCTION IF EXISTS retention_holds_release_only(), retention_holds_keep_rows()');
    }
};
