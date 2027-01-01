<?php

declare(strict_types=1);

namespace App\Modules\Core\Enums;

/**
 * Alasan mereset login dua langkah, disimpan di `audits`. Daftar tetap, karena teks bebas bisa memuat nama atau data
 * kesehatan. Catatan lama tidak bisa diubah, jadi nilai yang sudah dipakai tidak boleh diganti.
 */
enum ResetReason: string
{
    case DeviceLost = 'hp_hilang';

    case DeviceBroken = 'hp_rusak';

    case DeviceReplaced = 'hp_diganti';

    case AppRemoved = 'aplikasi_terhapus';

    public function label(): string
    {
        return match ($this) {
            self::DeviceLost => 'HP hilang atau dicuri',
            self::DeviceBroken => 'HP rusak',
            self::DeviceReplaced => 'HP diganti atau diatur ulang',
            self::AppRemoved => 'Aplikasi authenticator terhapus',
        };
    }
}
