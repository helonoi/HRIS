<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Waktu akunnya ditutup. Kosong berarti terbuka. */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestampTz('closed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('closed_at');
        });
    }
};
