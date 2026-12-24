<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Spasi dan karakter tak terlihat yang tidak boleh ada di awal dan akhir nama. Sama dengan yang dibuang
     * NameCleaner, tetapi ditulis di sini karena migrasi tidak boleh ikut berubah bersama kode dan Laravel.
     */
    private const string BLANK = '\u0009-\u000D\u0020\u0085\u00A0\u00AD\u034F\u061C\u115F\u1160\u1680\u17B4\u17B5\u180E'
        .'\u2000-\u200F\u2028\u2029\u202F\u205F-\u2065\u206A-\u206F\u2800\u3000\u3164\uFEFF\uFFA0'
        .'\U0001D159\U0001D173-\U0001D17A\U000E0020';

    /** Semua jenis spasi selain spasi biasa. Tidak boleh ada di mana pun, karena NameCleaner menggantinya dengan spasi biasa. */
    private const string OTHER_SPACE = '\u0009-\u000D\u0085\u00A0\u1160\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000\u3164';

    public function up(): void
    {
        Schema::create('legal_entities', function (Blueprint $table) {
            $table->id();
            $table->text('name');
            $table->boolean('is_active');
            $table->timestampsTz();
        });

        // Bagian terakhir, `|  `, menolak dua spasi biasa berturut-turut.
        DB::statement("ALTER TABLE legal_entities ADD CONSTRAINT legal_entities_name_check
            CHECK (name <> '' AND char_length(name) <= 150
                AND name !~ '^[".self::BLANK.']|['.self::BLANK."]$'
                AND name !~ '[".self::OTHER_SPACE."]|  ')");
        // Nama index dipakai SaveLegalEntity untuk mengenali nama ganda.
        DB::statement('CREATE UNIQUE INDEX legal_entities_name_unique ON legal_entities (lower(name))');
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_entities');
    }
};
