<?php

// Aturan yang sama di semua halaman struktur organisasi. Semua pengguna, peran, dan datanya karangan.

use App\Models\User;
use App\Modules\Organization\Filament\Resources\AssignmentReasons\Pages\ListAssignmentReasons;
use App\Modules\Organization\Filament\Resources\Departments\Pages\ListDepartments;
use App\Modules\Organization\Filament\Resources\JobGrades\Pages\ListJobGrades;
use App\Modules\Organization\Filament\Resources\Positions\Pages\ListPositions;
use App\Modules\Organization\Models\AssignmentReason;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\JobGrade;
use App\Modules\Organization\Models\Position;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\PeramburUji;

dataset('halaman struktur', [
    'departemen' => [Department::class, 'departemen', ListDepartments::class],
    'jabatan' => [Position::class, 'jabatan', ListPositions::class],
    'golongan' => [JobGrade::class, 'golongan', ListJobGrades::class],
    'alasan perubahan' => [AssignmentReason::class, 'alasan-perubahan', ListAssignmentReasons::class],
]);

beforeEach(function () {
    $this->masuk = fn (string $model, string ...$aksi): PeramburUji => AlatUjiOrganisasi::masukDenganIzin(
        $this, ...array_map(fn (string $nama): string => $nama.':'.class_basename($model), $aksi),
    );
});

it('mewajibkan izin sendiri di setiap halaman, juga lewat alamat langsung', function (string $model, string $slug) {
    $alamat = ["/admin/{$slug}", "/admin/{$slug}/tambah", "/admin/{$slug}/{$model::factory()->create()->id}/ubah"];
    $status = function (string ...$aksi) use ($model, $alamat): array {
        $browser = ($this->masuk)($model, ...$aksi);

        return array_map(fn (string $satu): int => $browser->buka($satu)->status(), $alamat);
    };

    expect($status())->toBe([403, 403, 403])
        ->and($status('View', 'Create', 'Update', 'Delete'))->toBe([403, 403, 403])
        ->and($status('ViewAny', 'View', 'Delete'))->toBe([200, 403, 403])
        ->and($status('ViewAny', 'Create'))->toBe([200, 200, 403])
        ->and($status('ViewAny', 'Update'))->toBe([200, 403, 200]);
})->with('halaman struktur');

it('menolak system admin di setiap halaman', function (string $model, string $slug) {
    $admin = User::factory()->withAppAuthentication()->create();
    Artisan::call('core:sinkron-izin');
    Artisan::call('core:beri-system-admin', ['email' => $admin->email]);
    $browser = new PeramburUji($this)->masuk($admin);

    $browser->buka('/admin')->assertOk()->assertDontSee("/admin/{$slug}");
    foreach (['', '/tambah', "/{$model::factory()->create()->id}/ubah"] as $halaman) {
        $browser->buka("/admin/{$slug}{$halaman}")->assertForbidden();
    }
})->with('halaman struktur');

it('menonaktifkan, mengaktifkan, dan menghapus dari daftar', function (string $model, string $slug, string $daftar) {
    $data = $model::factory()->create();
    $browser = ($this->masuk)($model, 'ViewAny', 'Update', 'Delete');
    $tekan = function (string $tombol) use ($browser, $slug, $daftar, $data): array {
        $browser->buka("/admin/{$slug}")->assertOk();

        return [AlatUjiOrganisasi::tekan($browser, $daftar, $tombol, $data), $data->fresh()?->is_active];
    };

    expect($tekan('deactivate'))->toBe([['Dinonaktifkan'], false])
        ->and($tekan('activate'))->toBe([['Diaktifkan'], true])
        ->and($tekan('delete'))->toBe([['Data berhasil dihapus'], null]);
})->with('halaman struktur');

it('tidak menjalankan tombol tanpa izinnya, juga bila dikirim paksa', function (string $model, string $slug, string $daftar) {
    $data = $model::factory()->create();

    foreach (['Delete' => ['deactivate', 'Nonaktifkan'], 'Update' => ['delete', 'Hapus']] as $izinLain => [$tombol, $label]) {
        $browser = ($this->masuk)($model, 'ViewAny', 'View', 'Create', $izinLain);
        $browser->buka("/admin/{$slug}")->assertOk()->assertDontSeeText($label);

        expect(AlatUjiOrganisasi::tekan($browser, $daftar, $tombol, $data))->toBe([])->and($data->fresh()?->is_active)->toBeTrue();
    }
})->with('halaman struktur');
