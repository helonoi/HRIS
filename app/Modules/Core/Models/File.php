<?php

declare(strict_types=1);

namespace App\Modules\Core\Models;

use App\Modules\Core\Contracts\FileType;
use App\Modules\Core\Policies\FilePolicy;
use Database\Factories\FileFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Keterangan satu berkas terenkripsi di disk `berkas`. Model jangkar: modul lain boleh membacanya,
 * tetapi hanya modul Core yang menulisnya.
 */
#[Hidden(['wrapped_key'])]
#[UseFactory(FileFactory::class)]
#[UsePolicy(FilePolicy::class)]
final class File extends Model
{
    /** @use HasFactory<FileFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    /**
     * Kolom yang diisi HasUuids. Key model tetap `id`.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['type' => FileType::class, 'expires_at' => 'datetime'];
    }
}
