<?php

// Semua pengguna, peran, karyawan, dan nomor di sini karangan.

use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Core\Enums\AccessAction;
use App\Modules\Organization\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Modules\Organization\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Modules\Organization\AlatUjiOrganisasi;
use Tests\Feature\Modules\Organization\AlatUjiPenempatan;
use Tests\Feature\PeramburUji;

const IZIN_HR = ['ViewAny:Employee', 'ViewAll:Employee', 'View:Employee', 'Reveal:Employee'];

beforeEach(function () {
    $this->travelTo('2027-03-10 12:00:00');
    $this->staf = Employee::factory()->withNpwp()->create(['name' => 'Staf Fiktif']);
    $this->buka = fn (PeramburUji $browser, Employee $orang): TestResponse => $browser->buka("/admin/karyawan/{$orang->id}");
    $this->tekan = fn (PeramburUji $browser, ?Employee $orang = null): TestResponse => $browser->panggil(ViewEmployee::class, 'mountAction', [], ['reveal', [], ['recordKey' => (string) ($orang ?? $this->staf)->id, 'schemaComponent' => 'infolist.data-pribadi']]);
    $this->akses = fn (): array => DB::table('access_logs')->where('subject_type', Employee::class)->orderBy('id')->get()
        ->map(fn (stdClass $baris): array => [$baris->action, $baris->subject_id])->all();
    // Nilai yang tampil setelah tombolnya ditekan, ditambah yang tersimpan di database dan tidak boleh terkirim kapan pun.
    $this->nilai = fn (Employee $orang): array => array_values(array_filter(array_map(fn (string $kolom) => $orang->fresh()->{$kolom},
        ['nik', 'npwp_number', 'bpjs_health_number', 'bpjs_employment_number', 'passport_number', 'residence_permit_number'])));
    $this->tersimpan = fn (Employee $orang): array => array_values(array_filter(array_intersect_key(
        (array) DB::table('employees')->where('id', $orang->id)->sole(), array_flip($orang->getHidden()))));
    $this->termuat = fn (array $nilai, TestResponse $respons): array => array_values(array_filter($nilai, fn (string $satu): bool => str_contains((string) $respons->getContent(), $satu)));
});

it('menyamarkan data pribadi sampai tombolnya ditekan, lalu menyamarkannya lagi', function (bool $asing, int $terisi, array $tampil) {
    $orang = $asing ? Employee::factory()->foreigner()->create(['bpjs_health_number' => null]) : $this->staf;
    $browser = AlatUjiOrganisasi::masukDenganIzin($this, ...IZIN_HR);
    [$nilai, $tersimpan] = [($this->nilai)($orang), ($this->tersimpan)($orang)];
    expect($nilai)->toHaveCount($asing ? 3 : 4);

    $awal = ($this->buka)($browser, $orang)->assertOk()->assertSeeTextInOrder(['Data pribadi', 'Tampilkan', 'Kewarganegaraan', '••••••••'])->assertDontSeeText($tampil)->assertDontSeeText('Sembunyikan');
    expect(substr_count($awal->getContent(), '••••••••'))->toBe($terisi)
        ->and(substr_count($awal->getContent(), 'Belum diisi'))->toBe(8 - $terisi)
        ->and(($this->termuat)([...$nilai, ...$tersimpan], $awal))->toBe([])
        ->and(($this->akses)())->toBe([['lihat', $orang->id]]);

    $dibuka = ($this->tekan)($browser, $orang)->assertOk();
    $html = $dibuka->json('components.0.effects.html');
    expect(($this->termuat)($nilai, $dibuka))->toBe($nilai)
        ->and(($this->termuat)($tersimpan, $dibuka))->toBe([])
        ->and($html)->toContain('Sembunyikan', ...$tampil)->not->toContain('••••••••')->not->toContain('Tampilkan')
        // Yang disimpan Livewire untuk permintaan berikutnya tidak memuatnya.
        ->and(array_filter($nilai, fn (string $satu): bool => str_contains($browser->snapshot[ViewEmployee::class], $satu)))->toBe([])
        ->and(($this->akses)())->toBe([['lihat', $orang->id], ['tampilkan', $orang->id]]);

    $sesudah = $browser->panggil(ViewEmployee::class, '$refresh')->assertOk();
    expect(($this->termuat)([...$nilai, ...$tersimpan], $sesudah))->toBe([])
        ->and($sesudah->json('components.0.effects.html'))->toContain('••••••••')->not->toContain($tampil[0])->not->toContain(last($tampil))
        ->and(($this->akses)())->toHaveCount(2);
})->with([
    'WNI' => [false, 5, ['Indonesia']],
    'WNA' => [true, 5, ['Jepang', '10 Mar 2028']],
]);

it('tidak menampilkan apa pun tanpa izinnya, juga bila izinnya dicabut saat halamannya terbuka', function () {
    $tanpa = AlatUjiOrganisasi::masukDenganIzin($this, 'ViewAny:Employee', 'ViewAll:Employee', 'View:Employee');
    ($this->buka)($tanpa, $this->staf)->assertOk()->assertDontSeeText(['Data pribadi', 'Tampilkan', 'NIK', 'Kewarganegaraan', '••••••••']);
    $jawaban = [($this->tekan)($tanpa)];

    $dicabut = AlatUjiOrganisasi::masukDenganIzin($this, ...IZIN_HR);
    ($this->buka)($dicabut, $this->staf)->assertOk()->assertSeeText('Tampilkan');
    Permission::findByName('Reveal:Employee')->roles()->sole()->revokePermissionTo('Reveal:Employee');
    $jawaban[] = ($this->tekan)($dicabut);

    foreach ($jawaban as $satu) {
        expect(($this->termuat)(($this->nilai)($this->staf), $satu))->toBe([]);
    }
    expect(array_column(($this->akses)(), 0))->toBe(['lihat', 'lihat']);
});

it('hanya berlaku untuk karyawan yang boleh dibuka pemegang izinnya', function () {
    [$manajer, $kerabat] = [Employee::factory()->create(), Employee::factory()->create()];
    $unit = AlatUjiPenempatan::unit();
    foreach ([[$manajer, null], [$kerabat, null], [$this->staf, $manajer]] as [$orang, $atasan]) {
        AlatUjiPenempatan::tulis($orang, '2027-01-01', $unit, ['manager_id' => $atasan]);
    }
    $browser = AlatUjiOrganisasi::masukDenganIzin($this, 'ViewAny:Employee', 'View:Employee', 'Reveal:Employee');
    $manajer->forceFill(['user_id' => User::query()->max('id')])->save();

    ($this->buka)($browser, $kerabat)->assertForbidden();
    // Policy-nya sendiri juga menolak, untuk pemakai lain di luar halaman ini.
    expect(array_map(fn (Employee $orang): bool => $manajer->user->can('reveal', $orang), [$this->staf, $kerabat]))->toBe([true, false]);
    ($this->buka)($browser, $this->staf)->assertOk();
    expect(($this->termuat)(($this->nilai)($this->staf), ($this->tekan)($browser)->assertOk()))->toHaveCount(4);

    // Permintaan yang diubah supaya menunjuk orang lain tidak menampilkan siapa pun.
    expect(($this->termuat)([...($this->nilai)($kerabat), ...($this->nilai)($this->staf)], ($this->tekan)($browser, $kerabat)))->toBe([]);

    // Halamannya masih terbuka ketika orangnya pindah ke atasan lain.
    AlatUjiPenempatan::tulis($this->staf, '2027-03-10', $unit, ['manager_id' => $kerabat]);
    ($this->tekan)($browser)->assertForbidden();
    expect(($this->akses)())->toBe([['lihat', $this->staf->id], ['tampilkan', $this->staf->id]]);
});

it('tetap tersamar bila penekanannya gagal dicatat', function () {
    $browser = AlatUjiOrganisasi::masukDenganIzin($this, ...IZIN_HR);
    ($this->buka)($browser, $this->staf)->assertOk();
    config(['app.debug' => false]);
    $this->mock(AccessLogger::class)->shouldReceive('record')->once()
        ->withArgs(fn (User $pelaku, AccessAction $aksi, Employee $orang): bool => $aksi === AccessAction::Reveal && $orang->is($this->staf))
        ->andThrow(new RuntimeException('Galat karangan'));

    expect(($this->termuat)(($this->nilai)($this->staf), ($this->tekan)($browser)->assertServerError()))->toBe([]);
});
