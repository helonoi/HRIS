<?php

use App\Models\Role;
use Spatie\Permission\DefaultTeamResolver;
use Spatie\Permission\Models\Permission;

/*
 * Peran dan izin (spatie/laravel-permission). Isinya sama dengan bawaan paket, kecuali model peran, yang ditambah
 * catatan audit. Nama tabel dan kolomnya juga ditulis di migrasi `create_permission_tables`, jadi jangan diubah di
 * sini saja.
 */
return [

    'models' => [
        'permission' => Permission::class,
        'role' => Role::class,
        'team' => null,
        'default_model' => null,
    ],

    'table_names' => [
        'roles' => 'roles',
        'permissions' => 'permissions',
        'model_has_permissions' => 'model_has_permissions',
        'model_has_roles' => 'model_has_roles',
        'role_has_permissions' => 'role_has_permissions',
    ],

    'column_names' => [
        'role_pivot_key' => null,
        'permission_pivot_key' => null,
        'model_morph_key' => 'model_id',
        'team_foreign_key' => 'team_id',
    ],

    // Izin diperiksa di Gate::before, sebelum policy. Karena itu nama izin dibatasi CHECK di database.
    'register_permission_check_method' => true,
    'register_octane_reset_listener' => false,

    'events_enabled' => false,
    'teams' => false,
    'team_resolver' => DefaultTeamResolver::class,
    'use_passport_client_credentials' => false,
    'enable_wildcard_permission' => false,

    // Nama izin dan peran tidak disebut di pesan penolakan.
    'display_permission_in_exception' => false,
    'display_role_in_exception' => false,

    'cache' => [
        'expiration_time' => DateInterval::createFromDateString('24 hours'),
        'key' => 'spatie.permission.cache',
        'store' => 'default',
    ],

];
