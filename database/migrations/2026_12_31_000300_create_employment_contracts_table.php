<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kontrak kerja karyawan. Semua tanggalnya hari terakhir atau hari pertama yang masih ikut dihitung. Kontrak berlaku
     * sampai ended_on bila terisi, lalu sampai ends_on, dan tanpa batas bila keduanya kosong.
     */
    public function up(): void
    {
        Schema::create('employment_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')
                ->constrained('employees', indexName: 'employment_contracts_employee_id_foreign')->restrictOnDelete();
            $table->foreignId('legal_entity_id')
                ->constrained('legal_entities', indexName: 'employment_contracts_legal_entity_id_foreign')->restrictOnDelete();
            $table->text('type');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->date('probation_ends_on')->nullable();
            // Diisi HR bila kontraknya berhenti lebih awal dari yang tertulis.
            $table->date('ended_on')->nullable();
            // Sengaja tanpa foreign key: pengguna tetap bisa dihapus, dan barisnya tetap ada dengan id lama.
            $table->bigInteger('recorder_id');
            $table->timestampTz('voided_at')->nullable();
            $table->timestampTz('created_at');
        });

        // CHECK yang hasilnya NULL dianggap lulus, jadi tanggal yang kosong tidak ditolak pemeriksaan urutan tanggal.
        // PostgreSQL menerima 'infinity' sebagai tanggal, yang akan meloloskan PKWT tanpa akhir.
        // Batas id pencatat: NIK dan nomor KK terdiri dari 16 digit, jadi tidak pernah bisa tersimpan di sana.
        DB::statement("ALTER TABLE employment_contracts
            ADD CONSTRAINT employment_contracts_type_check CHECK (type IN ('pkwt', 'pkwtt')),
            ADD CONSTRAINT employment_contracts_finite_check CHECK (isfinite(starts_on) AND isfinite(ends_on)
                AND isfinite(probation_ends_on) AND isfinite(ended_on)),
            ADD CONSTRAINT employment_contracts_ends_on_check CHECK ((type = 'pkwt') = (ends_on IS NOT NULL) AND ends_on >= starts_on),
            ADD CONSTRAINT employment_contracts_probation_check CHECK (probation_ends_on IS NULL
                OR (type = 'pkwtt' AND probation_ends_on >= starts_on)),
            ADD CONSTRAINT employment_contracts_ended_on_check CHECK (ended_on >= starts_on AND (ends_on IS NULL OR ended_on < ends_on)),
            ADD CONSTRAINT employment_contracts_recorder_id_check CHECK (recorder_id BETWEEN 1 AND 999999999999)");

        // Id karyawan ditulis sebagai rentang berisi satu angka, karena GiST baru mengenal bigint lewat extension btree_gist.
        DB::statement("ALTER TABLE employment_contracts ADD CONSTRAINT employment_contracts_no_overlap EXCLUDE USING gist (
            int8range(employee_id, employee_id, '[]') WITH &&,
            daterange(starts_on, coalesce(ended_on, ends_on), '[]') WITH &&) WHERE (voided_at IS NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('employment_contracts');
    }
};
