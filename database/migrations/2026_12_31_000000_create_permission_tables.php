<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Dari spatie/laravel-permission 8.6.7, tanpa cabang untuk fitur teams. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['permissions', 'roles'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('guard_name');
                $table->timestampsTz();
                $table->unique(['name', 'guard_name']);
            });
        }

        // Paket meloloskan pengguna sebelum policy diperiksa bila nama izinnya sama dengan nama aksi. Izin bernama
        // `view` akan membuka semua data yang policy-nya menolak.
        DB::statement("ALTER TABLE permissions ADD CONSTRAINT permissions_name_check CHECK (name ~ '^[A-Z][A-Za-z]*:[A-Z][A-Za-z0-9]*$')");

        foreach (['permission' => 'permissions', 'role' => 'roles'] as $singular => $plural) {
            Schema::create("model_has_{$plural}", function (Blueprint $table) use ($singular, $plural) {
                $table->foreignId("{$singular}_id")->constrained($plural)->cascadeOnDelete();
                $table->string('model_type');
                $table->unsignedBigInteger('model_id');
                $table->index(['model_id', 'model_type'], "model_has_{$plural}_model_id_model_type_index");
                $table->primary(["{$singular}_id", 'model_id', 'model_type'], "model_has_{$plural}_{$singular}_model_type_primary");
            });
        }

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->primary(['permission_id', 'role_id'], 'role_has_permissions_permission_id_role_id_primary');
        });

        // Bisa tertinggal dari database sebelumnya, padahal id di dalamnya sekarang milik peran lain.
        Cache::forget(config('permission.cache.key'));
    }

    public function down(): void
    {
        foreach (['role_has_permissions', 'model_has_roles', 'model_has_permissions', 'roles', 'permissions'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
