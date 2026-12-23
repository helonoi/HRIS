<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Nama asli berkas sengaja tidak disimpan, karena sering memuat NIK atau nama orang.
     */
    public function up(): void
    {
        Schema::create('files', function (Blueprint $table) {
            // Dipakai catatan akses, yang hanya menerima id bilangan bulat.
            $table->id();
            // Nama berkas di disk dan di alamatnya, supaya id yang berurutan tidak terlihat di sana.
            $table->uuid('uuid')->unique();
            // Nama class model pemilik. Policy model itu yang menentukan siapa boleh membuka berkasnya.
            $table->text('owner_type');
            $table->text('type');
            // Ukuran isi asli dalam byte, sebelum dienkripsi.
            $table->bigInteger('size');
            // Dikosongkan saat berkas dihapus, supaya sisa isinya tidak bisa dibuka lagi.
            $table->text('wrapped_key')->nullable();
            // Sengaja tanpa foreign key: pengguna tetap bisa dihapus, dan barisnya tetap ada dengan id lama.
            $table->bigInteger('uploader_id');
            $table->timestampTz('expires_at')->nullable();
            $table->softDeletesTz();
            $table->timestampsTz();
        });

        // NIK dan nomor KK terdiri dari 16 digit, jadi tidak pernah bisa tersimpan sebagai id pengunggah.
        DB::statement('ALTER TABLE files
            ADD CONSTRAINT files_uploader_id_check CHECK (uploader_id BETWEEN 1 AND 999999999999),
            ADD CONSTRAINT files_size_check CHECK (size > 0)');
    }

    /**
     * Ikut menghapus semua kunci berkas. Isi berkas yang sudah tersimpan tidak bisa dibuka lagi.
     */
    public function down(): void
    {
        Schema::dropIfExists('files');
    }
};
