<?php

// Semua berkas contoh disusun di sini byte demi byte. Tidak ada dokumen sungguhan.

use App\Models\User;
use App\Modules\Core\Contracts\FileVault;
use App\Modules\Core\Models\File;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File as Berkas;
use Illuminate\Support\Facades\Gate;

function simpanUjiHapus(?DateTimeInterface $kedaluwarsa = null): File
{
    return app(FileVault::class)->store(test()->sumber, User::class, test()->pengguna, $kedaluwarsa);
}

function bukaUjiHapus(File $file): string
{
    return implode('', iterator_to_array(app(FileVault::class)->open($file->uuid, test()->pengguna)->chunks));
}

/** @return array{disk: bool, kunci: bool, dihapus: ?string} Apa yang masih tersisa dari sebuah berkas. */
function keadaanUjiHapus(File $file): array
{
    $baris = DB::table('files')->where('id', $file->id)->sole();

    return [
        'disk' => file_exists(test()->disk.'/'.$file->uuid),
        'kunci' => $baris->wrapped_key !== null,
        'dihapus' => $baris->deleted_at === null ? null : Carbon::parse($baris->deleted_at)->utc()->toDateTimeString(),
    ];
}

beforeEach(function () {
    $this->folder = sys_get_temp_dir().'/hris-hapus-uji-'.bin2hex(random_bytes(8));
    $this->disk = "{$this->folder}/disk";
    $this->sumber = "{$this->folder}/sumber";
    // Lebih panjang dari dua potongan enkripsi.
    $this->isi = "%PDF-1.7\n".str_repeat("isi fiktif\n", 15_000)."%%EOF\n";
    $this->pengguna = User::factory()->create();

    mkdir($this->folder);
    file_put_contents($this->sumber, $this->isi);
    config([
        'filesystems.disks.berkas.root' => $this->disk,
        'filesystems.encryption.key' => 'base64:'.base64_encode(random_bytes(32)),
    ]);
    Gate::policy(User::class, (new class
    {
        public function openFile(): true
        {
            return true;
        }
    })::class);
    $this->travelTo('2027-01-15 08:30:00');
});

afterEach(fn () => Berkas::deleteDirectory($this->folder));

it('menutup akses seketika tanpa menyentuh isinya, dan aman dipanggil dua kali', function () {
    [$dihapus, $lain] = [simpanUjiHapus(), simpanUjiHapus()];
    // Listener tidak boleh diam-diam membatalkan penghapusan.
    File::deleting(fn (): bool => false);

    app(FileVault::class)->delete(strtoupper($dihapus->uuid));
    $this->travel(1)->hours();
    app(FileVault::class)->delete($dihapus->uuid);

    expect(fn () => bukaUjiHapus($dihapus))->toThrow(ModelNotFoundException::class)
        ->and(keadaanUjiHapus($dihapus))->toBe(['disk' => true, 'kunci' => true, 'dihapus' => '2027-01-15 08:30:00'])
        ->and(bukaUjiHapus($lain) === $this->isi)->toBeTrue();
});

it('menolak menghapus berkas yang tidak pernah ada', function (string $uuid) {
    expect(fn () => app(FileVault::class)->delete($uuid))->toThrow(ModelNotFoundException::class);
})->with(['0f8e2c1a-9b7d-4e6f-8a3b-5c4d3e2f1a0b', 'bukan-uuid', '']);

it('tidak jadi menghapus bila transaksi pemanggil dibatalkan', function () {
    $file = simpanUjiHapus();

    expect(fn () => DB::transaction(function () use ($file) {
        app(FileVault::class)->delete($file->uuid);
        throw new LogicException('dibatalkan pemanggil');
    }))->toThrow(LogicException::class, 'dibatalkan pemanggil')
        ->and(bukaUjiHapus($file) === $this->isi)->toBeTrue();
});

it('menutup berkas sementara tepat pada waktunya, apa pun zona waktu pemanggil', function (string $kelas) {
    // 16:00 WIB sama dengan 09:00 UTC.
    $kedaluwarsa = new $kelas('2027-01-15 16:00:00.9', new DateTimeZone('Asia/Jakarta'));
    $file = simpanUjiHapus($kedaluwarsa);

    expect($file->expires_at->toIso8601String())->toBe('2027-01-15T09:00:00+00:00')
        ->and($file->fresh()->expires_at->toIso8601String())->toBe('2027-01-15T09:00:00+00:00')
        // Objek milik pemanggil tidak ikut berubah.
        ->and($kedaluwarsa->format('H:i:s.v e'))->toBe('16:00:00.900 Asia/Jakarta');

    $this->travelTo('2027-01-15 08:59:59');
    expect(bukaUjiHapus($file) === $this->isi)->toBeTrue();
    $this->travelTo('2027-01-15 09:00:00');
    expect(fn () => bukaUjiHapus($file))->toThrow(ModelNotFoundException::class);
})->with([DateTimeImmutable::class, Carbon::class]);

it('menolak waktu kedaluwarsa yang sudah lewat, tanpa sisa', function (string $waktu) {
    expect(fn () => simpanUjiHapus(new DateTimeImmutable($waktu)))->toThrow(InvalidArgumentException::class, 'sudah lewat')
        ->and(DB::table('files')->count())->toBe(0)
        ->and(is_dir($this->disk))->toBeFalse();
})->with([
    'sedetik lalu' => ['2027-01-15 08:29:59'],
    'sekarang' => ['2027-01-15 08:30:00'],
    'lewat setelah dibulatkan ke bawah' => ['2027-01-15 08:30:00.9'],
    'zona waktu lain' => ['2027-01-15 15:00:00+07:00'],
]);
