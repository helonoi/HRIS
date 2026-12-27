<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Riwayat penempatan karyawan. Hanya tanggal mulai, tanpa tanggal akhir: yang berlaku adalah baris yang tidak
     * dibatalkan dengan tanggal terbesar yang tidak melewati tanggal yang ditanyakan.
     */
    public function up(): void
    {
        Schema::create('employee_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')
                ->constrained('employees', indexName: 'employee_assignments_employee_id_foreign')->restrictOnDelete();
            $table->date('effective_from');
            $table->text('status');
            $table->bigInteger('legal_entity_id')->nullable();
            $table->bigInteger('branch_id')->nullable();
            $table->bigInteger('department_id')->nullable();
            $table->bigInteger('position_id')->nullable();
            $table->foreignId('manager_id')->nullable()
                ->constrained('employees', indexName: 'employee_assignments_manager_id_foreign')->restrictOnDelete();
            $table->foreignId('reason_id')->nullable()
                ->constrained('assignment_reasons', indexName: 'employee_assignments_reason_id_foreign')->restrictOnDelete();
            // Jabatan semula selama penugasan sementara. Bisa milik badan hukum lain, jadi tidak ikut foreign key gabungan.
            $table->foreignId('original_position_id')->nullable()
                ->constrained('positions', indexName: 'employee_assignments_original_position_id_foreign')->restrictOnDelete();
            // Sengaja tanpa foreign key: pengguna tetap bisa dihapus, dan barisnya tetap ada dengan id lama.
            $table->bigInteger('recorder_id');
            $table->timestampTz('voided_at')->nullable();
            $table->timestampTz('created_at');

            // Badan hukumnya sudah pasti ada, karena ketiga tabel ini merujuknya. PostgreSQL melewati foreign key
            // gabungan yang salah satu kolomnya kosong, dan celah itu ditutup employee_assignments_completeness_check.
            $table->foreign(['branch_id', 'legal_entity_id'], 'employee_assignments_branch_id_foreign')
                ->references(['id', 'legal_entity_id'])->on('branches')->restrictOnDelete();
            $table->foreign(['legal_entity_id', 'department_id'], 'employee_assignments_department_id_foreign')
                ->references(['legal_entity_id', 'department_id'])->on('legal_entity_departments')->restrictOnDelete();
            $table->foreign(['legal_entity_id', 'position_id'], 'employee_assignments_position_id_foreign')
                ->references(['legal_entity_id', 'position_id'])->on('legal_entity_positions')->restrictOnDelete();
        });

        // CHECK yang hasilnya NULL dianggap lulus, jadi kelengkapannya dihitung dengan num_nulls(), yang tidak pernah NULL.
        // Atasan boleh kosong untuk yang masih bekerja, karena pimpinan puncak tidak punya atasan.
        // Batas id pencatat: NIK dan nomor KK terdiri dari 16 digit, jadi tidak pernah bisa tersimpan di sana.
        DB::statement("ALTER TABLE employee_assignments
            ADD CONSTRAINT employee_assignments_status_check CHECK (status IN ('onboarding', 'active', 'exited', 'did_not_join')),
            ADD CONSTRAINT employee_assignments_completeness_check CHECK (CASE WHEN status IN ('exited', 'did_not_join')
                THEN num_nonnulls(legal_entity_id, branch_id, department_id, position_id, reason_id, manager_id, original_position_id) = 0
                ELSE num_nulls(legal_entity_id, branch_id, department_id, position_id, reason_id) = 0 END),
            ADD CONSTRAINT employee_assignments_manager_id_check CHECK (manager_id IS DISTINCT FROM employee_id),
            ADD CONSTRAINT employee_assignments_recorder_id_check CHECK (recorder_id BETWEEN 1 AND 999999999999)");

        // Satu baris per karyawan per tanggal, dan sekaligus index untuk membaca penempatan menurut tanggal.
        DB::statement('CREATE UNIQUE INDEX employee_assignments_employee_id_effective_from_unique
            ON employee_assignments (employee_id, effective_from) WHERE voided_at IS NULL');
        // Untuk mencari bawahan langsung.
        DB::statement('CREATE INDEX employee_assignments_manager_id_index ON employee_assignments (manager_id) WHERE voided_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_assignments');
    }
};
