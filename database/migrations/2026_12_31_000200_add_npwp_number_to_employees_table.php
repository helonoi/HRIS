<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Boleh kosong untuk siapa pun, karena NIK Penduduk yang sudah padan berlaku sebagai NPWP. */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->text('npwp_number')->nullable();
            // Unik di blind index, yang sama untuk bentuk 15 dan 16 digit. Namanya dipakai SaveEmployee.
            $table->text('npwp_number_index')->nullable()->unique('employees_npwp_number_index_unique');
        });

        // Sama dengan CHECK untuk NIK di migrasi 2026_12_24_000400.
        DB::statement("ALTER TABLE employees
            ADD CONSTRAINT employees_npwp_number_pair_check CHECK ((npwp_number IS NULL) = (npwp_number_index IS NULL)),
            ADD CONSTRAINT employees_npwp_number_cipher_check CHECK (npwp_number ~ '^eyJpdiI6[A-Za-z0-9+/]+={0,2}$'),
            ADD CONSTRAINT employees_npwp_number_index_check CHECK (npwp_number_index ~ '^[0-9a-f]{64}$')");
    }

    /** Index dan CHECK ikut terhapus bersama kolomnya. */
    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['npwp_number', 'npwp_number_index']);
        });
    }
};
