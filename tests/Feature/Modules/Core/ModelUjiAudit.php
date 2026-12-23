<?php

namespace Tests\Feature\Modules\Core;

use App\Modules\Core\Casts\RupiahCast;
use App\Modules\Core\Contracts\AuditsSafely;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Contracts\Auditable;

/** Model untuk menguji AuditsSafely. Tabelnya dibuat di AuditsSafelyTest. */
class ModelUjiAudit extends Model implements Auditable
{
    use AuditsSafely, SoftDeletes;

    protected $table = 'uji_audit';

    protected $guarded = [];

    protected $hidden = ['nik'];

    /** Hanya `nama` yang benar. Sisanya kolom sensitif yang sengaja salah dimasukkan. */
    public array $auditInclude = ['nama', 'nik', 'rekening', 'gaji', 'pin'];

    public array $auditExclude = ['token'];

    protected function casts(): array
    {
        return ['nik' => 'encrypted', 'rekening' => 'encrypted', 'gaji' => RupiahCast::class, 'pin' => 'hashed'];
    }

    public function rekan(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'uji_audit_rekan', 'uji_id', 'rekan_id')->withPivot('tunjangan');
    }
}
