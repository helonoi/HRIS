<?php

// Semua pengguna, peran, dan email di sini karangan.

use App\Models\Role;
use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Core\Filament\Resources\Audits\Pages\ListAudits;
use App\Modules\Core\Models\Audit;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\Feature\PeramburUji;

const ALAMAT_RIWAYAT = '/admin/riwayat-perubahan';

beforeEach(function () {
    $this->siti = User::factory()->withRole()->withAppAuthentication()->createQuietly(['name' => 'Siti Fiktif']);
    $this->budi = User::factory()->createQuietly(['name' => 'Budi Fiktif']);
    $this->masuk = function (string ...$izin): PeramburUji {
        Role::findByName('Peran Fiktif')->givePermissionTo(array_map(fn (string $nama) => Permission::findOrCreate($nama), $izin));

        return new PeramburUji($this)->masuk($this->siti);
    };
    // Mencatat pembuatan peran bernama ini pada waktu UTC tertentu, atas nama pelakunya.
    $this->catat = function (string $peran, ?User $pelaku = null, string $waktu = '2026-12-10 05:00:00'): Role {
        $pelaku === null ? Auth::forgetGuards() : Auth::setUser($pelaku);
        $this->travelTo($waktu);
        $role = Role::query()->create(['name' => $peran]);
        $this->travelBack();
        Auth::forgetGuards();

        return $role;
    };
    $this->saring = fn (PeramburUji $browser, array $isian): string => $browser
        ->panggil(ListAudits::class, 'applyTableFilters', array_combine(array_map(fn (string $nama): string => "tableDeferredFilters.{$nama}", array_keys($isian)), $isian))
        ->assertOk()->json('components.0.effects.html');
});

/** @return list<array{int, string, string, int|null}> */
function aksesRiwayat(): array
{
    return DB::table('access_logs')->orderBy('id')->get()
        ->map(fn (object $baris): array => [$baris->user_id, $baris->action, $baris->subject_type, $baris->subject_id])->all();
}

it('menampilkan riwayat terbaru lebih dulu kepada pengguna berizin', function () {
    $lama = ($this->catat)('Peran Lama', $this->budi);
    Auth::setUser($this->budi);
    $lama->update(['name' => 'Peran Baru']);
    Auth::forgetGuards();

    ($this->masuk)('ViewAny:Audit')->buka(ALAMAT_RIWAYAT)->assertOk()->assertSeeTextInOrder([
        'Waktu', 'Pelaku', 'Jenis data', 'Kejadian', 'Nilai lama', 'Nilai baru',
        'Budi Fiktif', "ID {$this->budi->id}", 'Peran', "ID {$lama->id}", 'Diubah', 'name: Peran Lama', 'name: Peran Baru',
        'Budi Fiktif', 'Peran', 'Dibuat', 'name: Peran Lama',
    ]);
});

it('mencatat akses sekali saat dibuka, bukan saat menyaring atau pindah halaman', function () {
    array_map(fn (int $ke): Role => ($this->catat)(sprintf('Peran %02d', $ke), $this->budi), range(1, 11));
    $browser = ($this->masuk)('ViewAny:Audit');
    $browser->buka(ALAMAT_RIWAYAT)->assertOk()->assertSeeText('name: Peran 11')->assertDontSeeText('name: Peran 01');
    $akses = [[$this->siti->id, 'lihat', Audit::class, null]];
    expect(aksesRiwayat())->toBe($akses);

    expect($browser->panggil(ListAudits::class, 'nextPage')->assertOk()->json('components.0.effects.html'))->toContain('name: Peran 01')->not->toContain('name: Peran 11')
        ->and(($this->saring)($browser, ['pelaku.value' => (string) $this->budi->id]))->toContain('name: Peran 11')
        ->and(aksesRiwayat())->toBe($akses);

    $browser->buka(ALAMAT_RIWAYAT)->assertOk();
    expect(aksesRiwayat())->toBe([...$akses, ...$akses]);
});

it('menolak pengguna tanpa izin melihat daftar, tanpa mencatat akses', function (array $izin) {
    ($this->catat)('Peran Rahasia', $this->budi);
    $browser = ($this->masuk)(...$izin);

    $browser->buka('/admin')->assertOk()->assertDontSeeText('Riwayat Perubahan');
    $browser->buka(ALAMAT_RIWAYAT)->assertForbidden()->assertDontSeeText('Peran Rahasia');
    expect(aksesRiwayat())->toBe([]);
})->with(['tanpa izin' => [[]], 'izin lain' => [['View:Audit', 'ViewAny:User']]]);

it('tidak terbuka bagi system admin walau izinnya sudah dibuat', function () {
    $admin = User::factory()->withAppAuthentication()->create();
    Artisan::call('core:sinkron-izin');
    Artisan::call('core:beri-system-admin', ['email' => $admin->email]);

    new PeramburUji($this)->masuk($admin)->buka(ALAMAT_RIWAYAT)->assertForbidden();
    expect(aksesRiwayat())->toBe([])
        ->and(Permission::query()->where('name', 'like', '%:Audit')->pluck('name')->all())->toEqualCanonicalizing(['ViewAny:Audit', 'View:Audit']);
});

it('berhenti menampilkan riwayat begitu izinnya dicabut', function () {
    $browser = ($this->masuk)('ViewAny:Audit');
    $browser->buka(ALAMAT_RIWAYAT)->assertOk();
    Role::findByName('Peran Fiktif')->revokePermissionTo('ViewAny:Audit');

    $browser->panggil(ListAudits::class, '$refresh')->assertForbidden();
});

it('tidak menampilkan isinya bila aksesnya gagal dicatat', function () {
    ($this->catat)('Peran Rahasia', $this->budi);
    $browser = ($this->masuk)('ViewAny:Audit');
    // Dengan mode debug, halaman galatnya menampilkan potongan kode tes ini, termasuk nama perannya.
    config(['app.debug' => false]);
    $this->mock(AccessLogger::class)->shouldReceive('record')->once()->andThrow(new RuntimeException('Galat karangan'));

    $browser->buka(ALAMAT_RIWAYAT)->assertServerError()->assertDontSee('Peran Rahasia');
});

it('menampilkan kolom yang disamarkan sebagai berubah, tanpa nilainya', function () {
    $this->budi->update(['name' => 'Nama Rahasia']);

    ($this->masuk)('ViewAny:Audit')->buka(ALAMAT_RIWAYAT)->assertOk()
        ->assertSeeTextInOrder(['Tanpa login', 'Pengguna', "ID {$this->budi->id}", 'Diubah', 'name: berubah', 'name: berubah'])
        ->assertDontSee(['Nama Rahasia', 'Budi Fiktif', '[BERUBAH]']);
});

it('menulis kejadian khusus dan nilai kosong dengan jelas', function () {
    $this->budi->recordAuditEvent('peran_diganti', ['peran' => ''], ['peran' => 'Kasir <b>Fiktif</b>', 'berlaku_mulai' => '2026-12-01']);

    ($this->masuk)('ViewAny:Audit')->buka(ALAMAT_RIWAYAT)->assertOk()
        ->assertSeeTextInOrder(['Peran diganti', 'peran: kosong'])->assertSeeText('berlaku_mulai: 2026-12-01')
        ->assertSee('peran: Kasir &lt;b&gt;Fiktif&lt;/b&gt;', false);
});

it('menampilkan waktu dalam WIB, sedangkan yang tersimpan tetap UTC', function () {
    ($this->catat)('Peran Malam', $this->budi, '2026-12-31 18:30:05');
    // Waktu di dalam nilainya, misalnya kapan sebuah penempatan dibatalkan.
    $this->budi->recordAuditEvent('peran_diganti', new: ['berlaku_mulai' => '2026-06-30 17:00:00']);

    ($this->masuk)('ViewAny:Audit')->buka(ALAMAT_RIWAYAT)->assertOk()->assertSeeText(['1 Jan 2027 01:30:05 WIB', 'berlaku_mulai: 1 Jul 2026 00:00:00 WIB']);
    expect(DB::table('audits')->orderBy('id')->value('created_at'))->toBe('2026-12-31 18:30:05+00');
});

it('menyaring menurut tanggal WIB, pelaku, dan jenis data', function (array $isian, array $tampil) {
    $dewi = User::factory()->createQuietly(['id' => 7001, 'name' => 'Dewi Fiktif']);
    ($this->catat)('Peran A', $this->budi, '2026-12-09 16:59:59');
    ($this->catat)('Peran B', $this->budi, '2026-12-09 17:00:00');
    ($this->catat)('Peran C', $dewi, '2026-12-10 16:59:59');
    ($this->catat)('Peran D', $dewi, '2026-12-10 17:00:00');
    $this->travelTo('2026-12-20 05:00:00');
    $this->budi->recordAuditEvent('peran_diganti', new: ['peran' => 'Peran E']);
    $this->travelBack();

    $browser = ($this->masuk)('ViewAny:Audit');
    $browser->buka(ALAMAT_RIWAYAT)->assertOk();
    preg_match_all('/(?:name|peran): (Peran [A-E])/', ($this->saring)($browser, $isian), $temuan);

    expect($temuan[1])->toBe($tampil);
})->with([
    'tanpa saringan' => [[], ['Peran E', 'Peran D', 'Peran C', 'Peran B', 'Peran A']],
    'dari' => [['tanggal.dari' => '2026-12-10'], ['Peran E', 'Peran D', 'Peran C', 'Peran B']],
    'sampai' => [['tanggal.sampai' => '2026-12-10'], ['Peran C', 'Peran B', 'Peran A']],
    'satu hari' => [['tanggal.dari' => '2026-12-10', 'tanggal.sampai' => '2026-12-10'], ['Peran C', 'Peran B']],
    'pelaku' => [['pelaku.value' => '7001'], ['Peran D', 'Peran C']],
    'jenis data' => [['jenis.value' => User::class], ['Peran E']],
    'gabungan' => [['tanggal.dari' => '2026-12-11', 'pelaku.value' => '7001', 'jenis.value' => Role::class], ['Peran D']],
]);

it('menawarkan saringan hanya untuk pelaku dan jenis data yang punya catatan, juga bila akunnya sudah dihapus', function () {
    $dewi = User::factory()->createQuietly(['name' => 'Dewi Fiktif']);
    ($this->catat)('Peran Lama', $this->budi);
    ($this->catat)('Peran Baru', $dewi);
    $this->budi->deleteQuietly();

    $browser = ($this->masuk)('ViewAny:Audit');
    $browser->buka(ALAMAT_RIWAYAT)->assertOk()->assertSeeTextInOrder(['Dewi Fiktif', 'name: Peran Baru', 'Akun sudah dihapus', "ID {$this->budi->id}", 'name: Peran Lama'])
        ->assertSee('value="'.Role::class.'"', false)->assertDontSee('value="'.User::class.'"', false);
    $pilihan = $browser->panggil(ListAudits::class, 'callSchemaComponentMethod', [], ['tableFiltersForm.pelaku.value', 'getOptionsForJs'])->assertOk()->json('components.0.effects.returns.0');

    expect(array_column($pilihan, 'label'))->toBe(["Akun sudah dihapus (ID {$this->budi->id})", "Dewi Fiktif (ID {$dewi->id})"]);
});

it('hanya bisa dibaca, walau izin mengubahnya dikarang', function () {
    ($this->catat)('Peran Lama', $this->budi);
    $catatan = Audit::query()->sole();
    $aksi = ['create', 'update', 'delete', 'deleteAny', 'restore', 'restoreAny', 'forceDelete', 'forceDeleteAny', 'replicate', 'reorder'];
    $browser = ($this->masuk)('ViewAny:Audit', ...array_map(fn (string $nama): string => ucfirst($nama).':Audit', $aksi));
    expect(array_filter($aksi, fn (string $nama): bool => $this->siti->can($nama, $catatan)))->toBe([]);

    $browser->buka(ALAMAT_RIWAYAT)->assertOk()->assertDontSeeText(['Ubah', 'Hapus', 'Buat', 'Pulihkan'])->assertDontSee('fi-ta-record-checkbox', false);
    foreach (['create', "{$catatan->id}", "{$catatan->id}/edit", "{$catatan->id}/ubah"] as $alamat) {
        $browser->buka(ALAMAT_RIWAYAT."/{$alamat}")->assertNotFound();
    }

    $browser->buka(ALAMAT_RIWAYAT);
    foreach (['edit', 'delete', 'restore'] as $tombol) {
        $browser->panggil(ListAudits::class, 'mountAction', [], [$tombol, [], ['table' => true, 'recordKey' => (string) $catatan->id]])->assertOk();
        $browser->panggil(ListAudits::class, 'callMountedAction')->assertOk();
    }
    expect(Audit::query()->sole()->getAttributes())->toBe($catatan->getAttributes());
});
