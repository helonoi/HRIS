<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Yang tidak bisa dijaga CHECK: riwayat penempatan hanya dibatalkan satu kali, dan jabatan asli hanya diisi pada
     * alasan penugasan sementara. Pesannya disembunyikan Core, jadi galatnya dikenali dari SQLSTATE: P0001 untuk yang
     * pertama, 23514 untuk yang kedua. OR REPLACE, karena migrate:fresh meninggalkan fungsinya.
     */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION employee_assignments_void_only() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.voided_at IS NULL AND NEW.voided_at IS NOT NULL
                    AND to_jsonb(NEW) - 'voided_at' = to_jsonb(OLD) - 'voided_at' THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'employee_assignments hanya bisa dibatalkan, satu kali';
            END
            $$
            SQL);
        DB::statement('CREATE TRIGGER employee_assignments_void_only BEFORE UPDATE ON employee_assignments
            FOR EACH ROW EXECUTE FUNCTION employee_assignments_void_only()');
        // Per perintah, karena TRUNCATE tidak menjalankan trigger per baris.
        DB::statement('CREATE TRIGGER employee_assignments_keep_rows BEFORE DELETE OR TRUNCATE ON employee_assignments
            FOR EACH STATEMENT EXECUTE FUNCTION employee_assignments_void_only()');

        // Alasannya hanya berupa id, dan kodenya ada di tabel lain. Cukup diperiksa saat ditambah: barisnya tidak bisa
        // diubah, dan kode alasan bawaan juga tetap. AFTER, supaya CHECK dan foreign key menolak lebih dulu dengan namanya.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION employee_assignments_original_position() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.original_position_id IS NOT NULL)
                    <> EXISTS (SELECT FROM assignment_reasons WHERE id = NEW.reason_id AND code = 'temporary_assignment') THEN
                    RAISE EXCEPTION 'jabatan asli hanya untuk penugasan sementara, dan wajib di sana' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END
            $$
            SQL);
        DB::statement('CREATE TRIGGER employee_assignments_original_position AFTER INSERT ON employee_assignments
            FOR EACH ROW EXECUTE FUNCTION employee_assignments_original_position()');
    }

    public function down(): void
    {
        // CASCADE menghapus ketiga triggernya.
        DB::statement('DROP FUNCTION IF EXISTS employee_assignments_void_only(), employee_assignments_original_position() CASCADE');
    }
};
