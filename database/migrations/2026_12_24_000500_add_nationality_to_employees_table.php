<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array NUMBERS = ['passport_number', 'residence_permit_number'];

    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->text('nationality')->nullable();
            foreach (self::NUMBERS as $column) {
                $table->text($column)->nullable();
                $table->text("{$column}_index")->nullable();
            }
            $table->date('residence_permit_expires_on')->nullable();

            // Hanya paspor yang unik. Namanya dipakai SaveEmployee, begitu juga nama tiga CHECK kelengkapan di bawah.
            $table->unique('passport_number_index', 'employees_passport_number_index_unique');
        });

        foreach (self::NUMBERS as $column) {
            // Sama dengan CHECK untuk NIK di migrasi 000400.
            DB::statement("ALTER TABLE employees
                ADD CONSTRAINT employees_{$column}_pair_check CHECK (({$column} IS NULL) = ({$column}_index IS NULL)),
                ADD CONSTRAINT employees_{$column}_cipher_check CHECK ({$column} ~ '^eyJpdiI6[A-Za-z0-9+/]+={0,2}$'),
                ADD CONSTRAINT employees_{$column}_index_check CHECK ({$column}_index ~ '^[0-9a-f]{64}$')");
        }

        // CHECK yang hasilnya NULL dianggap lulus, jadi kewarganegaraan yang kosong ditolak CHECK tersendiri.
        // NOT VALID: karyawan lama tidak diperiksa, karena kewarganegaraannya tidak diketahui dan tidak boleh
        // ditebak, juga dari NIK, yang bisa dimiliki WNA. Barisnya wajib dilengkapi begitu diubah.
        DB::statement("ALTER TABLE employees
            ADD CONSTRAINT employees_nationality_check CHECK (nationality ~ '^[A-Z]{2}$'),
            ADD CONSTRAINT employees_nationality_required_check CHECK (nationality IS NOT NULL) NOT VALID,
            ADD CONSTRAINT employees_citizen_nik_check CHECK (nationality IS DISTINCT FROM 'ID' OR nik IS NOT NULL),
            ADD CONSTRAINT employees_foreigner_documents_check CHECK (nationality IS NULL OR nationality = 'ID'
                OR (passport_number IS NOT NULL AND residence_permit_number IS NOT NULL AND residence_permit_expires_on IS NOT NULL))");
    }

    /** Index dan CHECK ikut terhapus bersama kolomnya, termasuk CHECK yang juga menyebut `nik`. */
    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['nationality', 'residence_permit_expires_on',
                ...self::NUMBERS, ...array_map(fn (string $column): string => "{$column}_index", self::NUMBERS)]);
        });
    }
};
