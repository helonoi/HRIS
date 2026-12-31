<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Baris salah yang digantikan baris ini. Terisi berarti koreksi data, bukan perjalanan karier, sehingga `reason_id`
     * tetap memuat alasan aslinya. Isinya ikut dijaga trigger employee_assignments_void_only.
     */
    public function up(): void
    {
        // Foreign key gabungan, supaya yang dikoreksi selalu baris karyawan yang sama. Satu baris hanya dikoreksi sekali:
        // koreksi berikutnya mengoreksi penggantinya. Id-nya selalu lebih kecil, jadi jejaknya tidak bisa melingkar.
        DB::statement('ALTER TABLE employee_assignments
            ADD COLUMN corrects_id bigint,
            ADD CONSTRAINT employee_assignments_id_employee_id_unique UNIQUE (id, employee_id),
            ADD CONSTRAINT employee_assignments_corrects_id_unique UNIQUE (corrects_id),
            ADD CONSTRAINT employee_assignments_corrects_id_check CHECK (corrects_id < id),
            ADD CONSTRAINT employee_assignments_corrects_id_foreign FOREIGN KEY (corrects_id, employee_id)
                REFERENCES employee_assignments (id, employee_id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        // Constraint yang memakai kolomnya ikut terhapus.
        DB::statement('ALTER TABLE employee_assignments DROP COLUMN corrects_id, DROP CONSTRAINT employee_assignments_id_employee_id_unique');
    }
};
