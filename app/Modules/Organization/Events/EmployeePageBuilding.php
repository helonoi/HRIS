<?php

declare(strict_types=1);

namespace App\Modules\Organization\Events;

use App\Models\User;
use App\Modules\Organization\Models\Employee;
use Filament\Schemas\Components\Component;

/**
 * Halaman detail karyawan sedang disusun. Modul lain menambah bagiannya sendiri lewat listener, misalnya dokumen atau
 * gaji, tanpa mengubah modul Organization.
 *
 * Yang sudah dipastikan hanya bahwa $viewer boleh melihat karyawan ini, dan itu termasuk atasannya. Listener memeriksa izin
 * modulnya sendiri, dan mencatat akses ke data pribadi yang ditampilkannya. Event ini dikirim lagi setiap kali halamannya
 * diperbarui, jadi listener-nya tidak boleh mengubah data atau berjalan di antrean.
 */
final class EmployeePageBuilding
{
    /** @var list<array{int, Component}> */
    private array $sections = [];

    public function __construct(public readonly Employee $employee, public readonly User $viewer) {}

    /**
     * Bagian yang punya tombol harus diberi key(), supaya tombolnya tidak tertukar dengan tombol bernama sama di bagian lain.
     *
     * @param  int  $order  Dari yang terkecil, supaya urutannya tidak bergantung pada modul mana yang lebih dulu dimuat.
     */
    public function add(Component $section, int $order): void
    {
        $this->sections[] = [$order, $section];
    }

    /** @return list<Component> */
    public function sections(): array
    {
        $sections = $this->sections;
        usort($sections, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return array_column($sections, 1);
    }
}
