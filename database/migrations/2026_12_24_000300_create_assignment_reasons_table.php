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

    /** Alasan bawaan, kode => nama. Kodenya sama dengan enum AssignmentReasonCode. */
    private const array BUILTIN = [
        'initial_placement' => 'Penempatan awal',
        'promotion' => 'Promosi',
        'demotion' => 'Demosi',
        'transfer' => 'Mutasi',
        'legal_entity_change' => 'Pindah badan hukum',
        'temporary_assignment' => 'Penugasan sementara',
        'temporary_assignment_end' => 'Selesai penugasan sementara',
        'reorganization' => 'Reorganisasi',
        'manager_change' => 'Ganti atasan',
        'data_correction' => 'Koreksi data',
    ];

    public function up(): void
    {
        Schema::create('assignment_reasons', function (Blueprint $table) {
            $table->id();
            $table->text('name');
            $table->text('code')->nullable()->unique('assignment_reasons_code_unique');
            $table->boolean('is_active');
            $table->timestampsTz();
        });

        // Bagian terakhir, `|  `, menolak dua spasi biasa berturut-turut.
        DB::statement("ALTER TABLE assignment_reasons ADD CONSTRAINT assignment_reasons_name_check
            CHECK (name <> '' AND char_length(name) <= 150
                AND name !~ '^[".self::BLANK.']|['.self::BLANK."]$'
                AND name !~ '[".self::OTHER_SPACE."]|  ')");
        // Nama index dipakai SaveAssignmentReason untuk mengenali nama ganda.
        DB::statement('CREATE UNIQUE INDEX assignment_reasons_name_unique ON assignment_reasons (lower(name))');

        // Kesepuluh kode sudah terpakai alasan bawaan, jadi alasan lain tidak bisa diberi kode.
        DB::statement("ALTER TABLE assignment_reasons
            ADD CONSTRAINT assignment_reasons_code_check CHECK (code IN ('".implode("', '", array_keys(self::BUILTIN))."')),
            ADD CONSTRAINT assignment_reasons_is_active_check CHECK (is_active OR code IS NULL
                OR code NOT IN ('initial_placement', 'temporary_assignment', 'temporary_assignment_end', 'data_correction'))");

        foreach (self::BUILTIN as $code => $name) {
            DB::table('assignment_reasons')->insert(['name' => $name, 'code' => $code, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        // CHECK tidak bisa menolak penghapusan atau membandingkan dengan isi lama. Pesannya disembunyikan Core, jadi
        // galatnya dikenali dari SQLSTATE. OR REPLACE, karena migrate:fresh meninggalkan fungsinya.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION assignment_reasons_keep_builtin() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'alasan bawaan tidak bisa dihapus atau diganti kode dan namanya' USING ERRCODE = 'restrict_violation';
            END
            $$
            SQL);
        DB::statement('CREATE TRIGGER assignment_reasons_keep_builtin_delete BEFORE DELETE ON assignment_reasons
            FOR EACH ROW WHEN (OLD.code IS NOT NULL) EXECUTE FUNCTION assignment_reasons_keep_builtin()');
        DB::statement('CREATE TRIGGER assignment_reasons_keep_builtin_update BEFORE UPDATE ON assignment_reasons
            FOR EACH ROW WHEN (OLD.code IS NOT NULL AND (OLD.code, OLD.name) IS DISTINCT FROM (NEW.code, NEW.name))
            EXECUTE FUNCTION assignment_reasons_keep_builtin()');
        DB::statement('CREATE TRIGGER assignment_reasons_keep_builtin_truncate BEFORE TRUNCATE ON assignment_reasons
            FOR EACH STATEMENT EXECUTE FUNCTION assignment_reasons_keep_builtin()');
    }

    public function down(): void
    {
        // Trigger ikut terhapus bersama tabelnya, tetapi fungsinya tidak.
        Schema::dropIfExists('assignment_reasons');
        DB::statement('DROP FUNCTION IF EXISTS assignment_reasons_keep_builtin()');
    }
};
