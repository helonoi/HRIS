<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Isinya diganti seluruhnya setiap impor, jadi `id` berubah dan tidak boleh dirujuk tabel lain.
     */
    public function up(): void
    {
        Schema::create('regulation_parameters', function (Blueprint $table) {
            $table->id();
            $table->text('kode');
            $table->text('parameter')->nullable();
            $table->text('kategori')->nullable();
            // Tanpa presisi. decimal() selalu memakai presisi, sehingga PostgreSQL membulatkan angka panjang tanpa error.
            $table->rawColumn('nilai', 'numeric');
            $table->text('satuan');
            $table->rawColumn('batas_bawah', 'numeric')->nullable();
            $table->rawColumn('batas_atas', 'numeric')->nullable();
            $table->text('satuan_batas')->nullable();
            $table->date('berlaku_sejak');
            $table->date('berlaku_sampai')->nullable();
            $table->text('dasar_hukum');
            $table->text('sumber')->nullable();
            $table->jsonb('diverifikasi_oleh');
            $table->date('tanggal_verifikasi');
            $table->timestampTz('diimpor_pada');
            $table->text('hash_file');

            $table->unique(['kode', 'berlaku_sejak']);
        });

        DB::statement('ALTER TABLE regulation_parameters
            ADD CONSTRAINT regulation_parameters_berlaku_check CHECK (berlaku_sampai >= berlaku_sejak),
            ADD CONSTRAINT regulation_parameters_batas_check CHECK (batas_atas >= batas_bawah)');
    }

    public function down(): void
    {
        Schema::dropIfExists('regulation_parameters');
    }
};
