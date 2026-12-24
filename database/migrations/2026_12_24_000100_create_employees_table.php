<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Karakter yang tidak boleh ada di awal dan akhir. Alasannya ada di migrasi `legal_entities`. */
    private const string BLANK = '\u0009-\u000D\u0020\u0085\u00A0\u00AD\u034F\u061C\u115F\u1160\u1680\u17B4\u17B5\u180E'
        .'\u2000-\u200F\u2028\u2029\u202F\u205F-\u2065\u206A-\u206F\u2800\u3000\u3164\uFEFF\uFFA0'
        .'\U0001D159\U0001D173-\U0001D17A\U000E0020';

    /** Jenis spasi yang tidak boleh ada di mana pun. Alasannya juga ada di migrasi `legal_entities`. */
    private const string OTHER_SPACE = '\u0009-\u000D\u0085\u00A0\u1160\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000\u3164';

    public function up(): void
    {
        // Nama index dipakai SaveEmployee untuk membedakan nomor induk ganda dan akun ganda.
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->text('employee_number');
            $table->text('name');
            $table->foreignId('user_id')->nullable()->unique('employees_user_id_unique')
                ->constrained('users', indexName: 'employees_user_id_foreign')->restrictOnDelete();
            $table->timestampsTz();
        });

        foreach (['employee_number', 'name'] as $column) {
            // Bagian terakhir, `|  `, menolak dua spasi biasa berturut-turut.
            DB::statement("ALTER TABLE employees ADD CONSTRAINT employees_{$column}_check
                CHECK ({$column} <> '' AND char_length({$column}) <= 150
                    AND {$column} !~ '^[".self::BLANK.']|['.self::BLANK."]$'
                    AND {$column} !~ '[".self::OTHER_SPACE."]|  ')");
        }

        // Tanpa spasi, supaya `EMP 01` dan `emp01` dianggap nomor yang sama. Selain spasi biasa sudah ditolak CHECK.
        DB::statement("CREATE UNIQUE INDEX employees_employee_number_unique ON employees (lower(replace(employee_number, ' ', '')))");
    }

    public function down(): void
    {
        Schema::dropIfExists('employees');
    }
};
