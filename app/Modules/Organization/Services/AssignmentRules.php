<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Modules\Organization\Contracts\AssignmentStatus;
use App\Modules\Organization\Contracts\PositionGradeEntry;
use App\Modules\Organization\Enums\AssignmentReasonCode;
use App\Modules\Organization\Exceptions\AssignmentRejected;
use App\Modules\Organization\Models\EmployeeAssignment;
use Illuminate\Support\Collection;

/** Aturan status dan alasan untuk perubahan penempatan biasa. Tidak membaca database. Internal modul Organization. */
final class AssignmentRules
{
    /** Alasan yang tidak bisa dipilih di perubahan biasa, karena syaratnya berbeda. */
    private const array SEPARATE = [
        AssignmentReasonCode::DataCorrection, AssignmentReasonCode::TemporaryAssignment, AssignmentReasonCode::TemporaryAssignmentEnd,
    ];

    /**
     * @param  AssignmentReasonCode|null  $reason  Null untuk alasan buatan HR.
     * @param  EmployeeAssignment|null  $replaced  Baris yang digantikan, yang masih bekerja. Null untuk penempatan pertama, termasuk saat masuk lagi.
     * @param  EmployeeAssignment|null  $next  Perubahan berikutnya yang sudah tercatat.
     *
     * @throws AssignmentRejected
     */
    public static function checkStatus(AssignmentStatus $status, ?AssignmentReasonCode $reason, ?EmployeeAssignment $replaced, ?EmployeeAssignment $next): void
    {
        $initial = $reason === AssignmentReasonCode::InitialPlacement;
        $joining = $replaced?->status === AssignmentStatus::Onboarding && $status === AssignmentStatus::Active;

        $message = match (true) {
            in_array($status, [AssignmentStatus::Exited, AssignmentStatus::DidNotJoin], true) => 'Keluar dan batal bergabung dicatat lewat prosesnya sendiri, bukan lewat perubahan penempatan.',
            in_array($reason, self::SEPARATE, true) => 'Koreksi data dan penugasan sementara dicatat lewat prosesnya sendiri, bukan lewat perubahan penempatan.',
            $replaced === null && ! ($status === AssignmentStatus::Onboarding && $initial) => 'Penempatan pertama harus berstatus onboarding dengan alasan penempatan awal.',
            $replaced?->status === AssignmentStatus::Active && $status === AssignmentStatus::Onboarding => 'Karyawan yang sudah aktif tidak bisa kembali ke onboarding.',
            $joining && ! $initial => 'Perubahan dari onboarding ke aktif memakai alasan penempatan awal.',
            $replaced !== null && ! $joining && $initial => 'Alasan penempatan awal hanya untuk penempatan pertama dan perubahan dari onboarding ke aktif.',
            // Tanpa ini, karyawannya menjadi aktif dua kali, atau kembali onboarding sesudah aktif.
            $joining && $next !== null && $next->status !== AssignmentStatus::Exited => 'Menurut perubahan yang sudah tercatat mulai '
                .$next->effective_from->translatedFormat('j F Y').', karyawan ini masih onboarding sampai sehari sebelumnya. Koreksi perubahan itu.',
            default => null,
        };

        if ($message !== null) {
            throw new AssignmentRejected($message);
        }
    }

    /**
     * Status setiap penempatan harus bisa mengikuti status sebelumnya. Untuk koreksi dan pembatalan, yang mengubah apa
     * yang mendahului perubahan berikutnya.
     *
     * @param  Collection<int, EmployeeAssignment>  $rows  Semua yang berlaku milik seorang karyawan, dari tanggal terlama.
     *
     * @throws AssignmentRejected
     */
    public static function checkOrder(Collection $rows, int $initialReasonId): void
    {
        $ended = [AssignmentStatus::Exited, AssignmentStatus::DidNotJoin];
        $previous = null;

        foreach ($rows as $row) {
            $initial = $row->reason_id === $initialReasonId;
            $valid = match (true) {
                $previous === null => true,
                in_array($previous->status, $ended, true) => $initial,
                $row->status === AssignmentStatus::Exited => true,
                $row->status === AssignmentStatus::Active => $initial === ($previous->status === AssignmentStatus::Onboarding),
                default => $previous->status === AssignmentStatus::Onboarding && ! $initial,
            };

            if (! $valid) {
                throw new AssignmentRejected('Perubahan mulai '.$row->effective_from->translatedFormat('j F Y')
                    .' tidak lagi sesuai dengan status sebelumnya. Koreksi atau batalkan perubahan itu lebih dulu.');
            }

            $previous = $row;
        }
    }

    /**
     * Kedua golongan dibaca pada tanggal mulai perubahannya, supaya perubahan golongan jabatan itu sendiri tidak terbaca
     * sebagai promosi atau demosi.
     *
     * @param  AssignmentReasonCode|null  $reason  Null untuk alasan buatan HR, yang tidak punya syarat.
     * @param  bool  $onlyManagerChanged  Status dan unitnya sama dengan penempatan yang digantikan.
     * @param  PositionGradeEntry|null  $oldGrade  Null bila golongan jabatan semula belum berlaku pada tanggal itu.
     *
     * @throws AssignmentRejected
     */
    public static function checkReason(?AssignmentReasonCode $reason, bool $onlyManagerChanged, bool $legalEntityChanged, ?PositionGradeEntry $oldGrade, PositionGradeEntry $newGrade): void
    {
        $graded = in_array($reason, [AssignmentReasonCode::Promotion, AssignmentReasonCode::Demotion, AssignmentReasonCode::Transfer], true);
        // Positif berarti golongannya naik.
        $change = $newGrade->rank <=> $oldGrade?->rank;

        $message = match (true) {
            $reason === AssignmentReasonCode::ManagerChange && ! $onlyManagerChanged => 'Alasan ganti atasan hanya untuk perubahan yang hanya mengganti atasannya. Pilih alasan lain.',
            $reason === AssignmentReasonCode::Transfer && $onlyManagerChanged => 'Hanya atasannya yang berubah, jadi ini bukan mutasi. Pakai alasan ganti atasan.',
            $graded && $oldGrade === null => 'Golongan jabatan semula belum berlaku pada tanggal ini, jadi alasannya tidak bisa diperiksa. Lengkapi golongannya lebih dulu.',
            $reason === AssignmentReasonCode::Promotion && $change <= 0 => 'Promosi harus ke jabatan dengan golongan yang lebih tinggi.',
            $reason === AssignmentReasonCode::Demotion && $change >= 0 => 'Demosi harus ke jabatan dengan golongan yang lebih rendah.',
            $reason === AssignmentReasonCode::Transfer && $change !== 0 => 'Mutasi harus ke jabatan dengan golongan yang sama. Pakai promosi atau demosi bila golongannya berubah.',
            $reason === AssignmentReasonCode::LegalEntityChange && ! $legalEntityChanged => 'Pindah badan hukum harus ke badan hukum yang berbeda.',
            default => null,
        };

        if ($message !== null) {
            throw new AssignmentRejected($message);
        }
    }
}
