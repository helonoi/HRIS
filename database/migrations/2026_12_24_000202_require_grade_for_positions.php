<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Diperiksa saat commit, karena jabatan dan golongannya, atau pembatalan dan penggantinya, adalah dua perintah.
     * Riwayat hanya bisa dihapus bersama jabatannya. Jabatannya dikunci, supaya dua orang yang masing-masing
     * membatalkan baris berbeda tidak sama-sama mengira baris yang lain masih berlaku.
     */
    public function up(): void
    {
        // OR REPLACE, karena migrate:fresh menghapus tabel dan trigger tetapi meninggalkan fungsinya.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION positions_require_grade() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                checked bigint := to_jsonb(COALESCE(NEW, OLD)) ->> TG_ARGV[0];
            BEGIN
                PERFORM FROM positions WHERE id = checked FOR NO KEY UPDATE;
                IF FOUND AND (TG_OP = 'DELETE'
                    OR NOT EXISTS (SELECT FROM position_grades WHERE position_id = checked AND voided_at IS NULL)) THEN
                    RAISE EXCEPTION 'jabatan harus punya golongan' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END
            $$
            SQL);
        DB::statement("CREATE CONSTRAINT TRIGGER positions_require_grade AFTER INSERT ON positions
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION positions_require_grade('id')");
        DB::statement("CREATE CONSTRAINT TRIGGER positions_require_grade AFTER UPDATE OR DELETE ON position_grades
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION positions_require_grade('position_id')");
    }

    public function down(): void
    {
        // CASCADE menghapus kedua triggernya.
        DB::statement('DROP FUNCTION IF EXISTS positions_require_grade() CASCADE');
    }
};
