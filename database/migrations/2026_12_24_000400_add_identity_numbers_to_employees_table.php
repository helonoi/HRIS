<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array COLUMNS = ['nik', 'bpjs_health_number', 'bpjs_employment_number'];

    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            foreach (self::COLUMNS as $column) {
                $table->text($column)->nullable();
                // Unik di blind index, karena ciphertext nomor yang sama selalu berbeda. Namanya dipakai SaveEmployee.
                $table->text("{$column}_index")->nullable()->unique("employees_{$column}_index_unique");
            }
        });

        foreach (self::COLUMNS as $column) {
            // CHECK pasangan dipisah, karena CHECK yang hasilnya NULL dianggap lulus.
            DB::statement("ALTER TABLE employees
                ADD CONSTRAINT employees_{$column}_pair_check CHECK (({$column} IS NULL) = ({$column}_index IS NULL)),
                ADD CONSTRAINT employees_{$column}_cipher_check CHECK ({$column} ~ '^eyJpdiI6[A-Za-z0-9+/]+={0,2}$'),
                ADD CONSTRAINT employees_{$column}_index_check CHECK ({$column}_index ~ '^[0-9a-f]{64}$')");
        }
    }

    /** Index dan CHECK ikut terhapus bersama kolomnya. */
    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn([...self::COLUMNS, ...array_map(fn (string $column): string => "{$column}_index", self::COLUMNS)]);
        });
    }
};
