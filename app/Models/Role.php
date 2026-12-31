<?php

namespace App\Models;

use App\Modules\Core\Contracts\AuditsSafely;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\Permission\Models\Role as PackageRole;

/** Peran dari paket, ditambah catatan audit. Izinnya hanya diubah lewat ChangeRolePermissions di modul Core. */
class Role extends PackageRole implements Auditable
{
    use AuditsSafely;

    /** @var list<string> Dua yang terakhir bukan kolom, melainkan nama izin yang dicatat RolePermissionWriter. */
    protected array $auditInclude = ['name', 'guard_name', 'izin_ditambah', 'izin_dicabut'];
}
