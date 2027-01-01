<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Yang tidak bisa dijaga CHECK: kontrak hanya bisa diakhiri satu kali lalu dibatalkan satu kali, dan barisnya tidak bisa
     * dihapus. Yang sudah dibatalkan tidak berubah lagi. Pesannya disembunyikan Core, jadi galatnya dikenali dari SQLSTATE
     * P0001. OR REPLACE, karena migrate:fresh meninggalkan fungsinya.
     */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION employment_contracts_end_or_void_only() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.voided_at IS NULL AND (
                    (NEW.voided_at IS NOT NULL AND to_jsonb(NEW) - 'voided_at' = to_jsonb(OLD) - 'voided_at')
                    OR (OLD.ended_on IS NULL AND NEW.ended_on IS NOT NULL AND to_jsonb(NEW) - 'ended_on' = to_jsonb(OLD) - 'ended_on')) THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'employment_contracts hanya bisa diakhiri atau dibatalkan, masing-masing satu kali';
            END
            $$
            SQL);
        DB::statement('CREATE TRIGGER employment_contracts_end_or_void_only BEFORE UPDATE ON employment_contracts
            FOR EACH ROW EXECUTE FUNCTION employment_contracts_end_or_void_only()');
        // Per perintah, karena TRUNCATE tidak menjalankan trigger per baris.
        DB::statement('CREATE TRIGGER employment_contracts_keep_rows BEFORE DELETE OR TRUNCATE ON employment_contracts
            FOR EACH STATEMENT EXECUTE FUNCTION employment_contracts_end_or_void_only()');
    }

    public function down(): void
    {
        // CASCADE menghapus kedua triggernya.
        DB::statement('DROP FUNCTION IF EXISTS employment_contracts_end_or_void_only() CASCADE');
    }
};
