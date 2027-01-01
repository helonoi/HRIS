<?php

declare(strict_types=1);

namespace App\Modules\Core\Models;

use App\Modules\Core\Policies\RetentionPeriodPolicy;
use Database\Factories\RetentionPeriodFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Masa simpan satu jenis data mulai tanggal tertentu. Hanya bisa ditambah. Internal modul Core. */
#[UseFactory(RetentionPeriodFactory::class)]
#[UsePolicy(RetentionPeriodPolicy::class)]
final class RetentionPeriod extends Model
{
    /** @use HasFactory<RetentionPeriodFactory> */
    use HasFactory;

    public const null UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        // Dengan format, supaya yang tersimpan dan dikirim hanya tanggalnya, tanpa jam dan zona.
        return ['effective_from' => 'immutable_date:Y-m-d'];
    }

    /** Dilewati setiap UPDATE dan DELETE dari sebuah model. Lewat query builder ditolak trigger di database. */
    protected function setKeysForSaveQuery($query): never
    {
        throw new LogicException('Masa simpan tidak bisa diubah atau dihapus. Tambahkan baris baru.');
    }
}
