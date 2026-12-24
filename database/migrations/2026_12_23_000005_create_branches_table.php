<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Karakter yang tidak boleh ada di awal dan akhir nama. Alasannya ada di migrasi `legal_entities`. */
    private const string BLANK = '\u0009-\u000D\u0020\u0085\u00A0\u00AD\u034F\u061C\u115F\u1160\u1680\u17B4\u17B5\u180E'
        .'\u2000-\u200F\u2028\u2029\u202F\u205F-\u2065\u206A-\u206F\u2800\u3000\u3164\uFEFF\uFFA0'
        .'\U0001D159\U0001D173-\U0001D17A\U000E0020';

    /** Jenis spasi yang tidak boleh ada di mana pun. Alasannya juga ada di migrasi `legal_entities`. */
    private const string OTHER_SPACE = '\u0009-\u000D\u0085\u00A0\u1160\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000\u3164';

    public function up(): void
    {
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('legal_entity_id')
                ->constrained('legal_entities', indexName: 'branches_legal_entity_id_foreign')->restrictOnDelete();
            $table->text('name');
            $table->text('time_zone');
            $table->boolean('is_active');
            $table->timestampsTz();

            // Untuk foreign key gabungan dari tabel lain, supaya cabang yang sudah dipakai tidak bisa pindah badan hukum.
            $table->unique(['id', 'legal_entity_id'], 'branches_id_legal_entity_id_unique');
        });

        // Di pola nama, `|  ` menolak dua spasi biasa berturut-turut.
        DB::statement("ALTER TABLE branches
            ADD CONSTRAINT branches_name_check CHECK (name <> '' AND char_length(name) <= 150
                AND name !~ '^[".self::BLANK.']|['.self::BLANK."]$'
                AND name !~ '[".self::OTHER_SPACE."]|  '),
            ADD CONSTRAINT branches_time_zone_check CHECK (time_zone IN ('Asia/Jakarta', 'Asia/Makassar', 'Asia/Jayapura'))");
        // Nama index dipakai SaveBranch untuk mengenali nama ganda.
        DB::statement('CREATE UNIQUE INDEX branches_legal_entity_id_name_unique ON branches (legal_entity_id, lower(name))');
    }

    public function down(): void
    {
        Schema::dropIfExists('branches');
    }
};
