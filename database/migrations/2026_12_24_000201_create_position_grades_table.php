<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Riwayat golongan jabatan. Hanya tanggal mulai, tanpa tanggal akhir: yang berlaku adalah baris yang tidak
     * dibatalkan dengan tanggal terbesar yang tidak melewati tanggal yang ditanyakan.
     */
    public function up(): void
    {
        Schema::create('position_grades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('position_id')->constrained('positions', indexName: 'position_grades_position_id_foreign')->restrictOnDelete();
            $table->foreignId('job_grade_id')->constrained('job_grades', indexName: 'position_grades_job_grade_id_foreign')->restrictOnDelete();
            $table->date('effective_from');
            $table->timestampTz('voided_at')->nullable();
            $table->timestampTz('created_at');
        });

        // Nama index dipakai SetPositionGrade untuk mengenali tanggal ganda.
        DB::statement('CREATE UNIQUE INDEX position_grades_position_id_effective_from_unique
            ON position_grades (position_id, effective_from) WHERE voided_at IS NULL');

        // OR REPLACE, karena migrate:fresh menghapus tabel dan trigger tetapi meninggalkan fungsinya.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION position_grades_void_only() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.voided_at IS NOT NULL OR to_jsonb(NEW) - 'voided_at' <> to_jsonb(OLD) - 'voided_at' THEN
                    RAISE EXCEPTION 'position_grades hanya bisa dibatalkan, satu kali';
                END IF;
                RETURN NEW;
            END
            $$
            SQL);
        DB::statement('CREATE TRIGGER position_grades_void_only BEFORE UPDATE ON position_grades
            FOR EACH ROW EXECUTE FUNCTION position_grades_void_only()');
    }

    public function down(): void
    {
        // Trigger ikut terhapus bersama tabelnya, tetapi fungsinya tidak.
        Schema::dropIfExists('position_grades');
        DB::statement('DROP FUNCTION IF EXISTS position_grades_void_only()');
    }
};
