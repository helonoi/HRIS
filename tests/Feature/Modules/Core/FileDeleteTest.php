<?php

// Semua berkas contoh disusun di sini byte demi byte. Tidak ada dokumen sungguhan.

use App\Models\User;
use App\Modules\Core\Contracts\FileVault;
use App\Modules\Core\Models\File;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File as Berkas;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;

function simpanUjiHapus(?DateTimeInterface $kedaluwarsa = null): File
{
    return app(FileVault::class)->store(test()->sumber, User::class, test()->pengguna, $kedaluwarsa);
}

function hapusUjiHapus(): File
{
    $file = simpanUjiHapus();
    app(FileVault::class)->delete($file->uuid);

    return $file;
}

function bukaUjiHapus(File $file): string
{
    return implode('', iterator_to_array(app(FileVault::class)->open($file->uuid, test()->pengguna)->chunks));
}

/** Kode keluar dan teks perintahnya. */
function bersihkanUjiHapus(): array
{
    return [Artisan::call('berkas:bersihkan'), trim(Artisan::output())];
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

function logUjiHapus(): string
{
    return (string) @file_get_contents(test()->folder.'/log');
}

/** Disk sungguhan yang menjalankan $sela satu kali, tepat sebelum isi pertama dihapus. */
function selaUjiHapus(Closure $sela): void
{
    $atur = config('filesystems.disks.berkas');
    $adapter = new class($atur['root'], $sela) extends LocalFilesystemAdapter
    {
        public function __construct(string $akar, private ?Closure $sela)
        {
            parent::__construct($akar);
        }

        public function delete(string $path): void
        {
            [$sela, $this->sela] = [$this->sela, null];
            $sela === null ?: $sela();
            parent::delete($path);
        }
    };
    Storage::set('berkas', new FilesystemAdapter(new Filesystem($adapter), $adapter, $atur));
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
        'logging.default' => 'single',
        'logging.channels.single.path' => "{$this->folder}/log",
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
        ->and(bersihkanUjiHapus())->toBe([0, 'Berkas dibersihkan: 0. Gagal: 0.'])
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

it('membuang isi dan kunci berkas yang dihapus atau kedaluwarsa saja, dan aman dijalankan dua kali', function () {
    $dihapus = hapusUjiHapus();
    $kedaluwarsa = simpanUjiHapus(now()->addHour());
    $keduanya = simpanUjiHapus(now()->addMinute());
    app(FileVault::class)->delete($keduanya->uuid);
    $belum = simpanUjiHapus(now()->addHour()->addSecond());
    $tetap = simpanUjiHapus();
    $semula = DB::table('files')->whereIn('id', [$belum->id, $tetap->id])->orderBy('id')->get()->all();

    // Tepat di waktu kedaluwarsanya sudah ikut dibuang.
    $this->travelTo('2027-01-15 09:30:00');

    expect(bersihkanUjiHapus())->toBe([0, 'Berkas dibersihkan: 3. Gagal: 0.']);
    expect(bersihkanUjiHapus())->toBe([0, 'Berkas dibersihkan: 0. Gagal: 0.'])
        ->and(keadaanUjiHapus($dihapus))->toBe(['disk' => false, 'kunci' => false, 'dihapus' => '2027-01-15 08:30:00'])
        ->and(keadaanUjiHapus($kedaluwarsa))->toBe(['disk' => false, 'kunci' => false, 'dihapus' => '2027-01-15 09:30:00'])
        ->and(keadaanUjiHapus($keduanya))->toBe(['disk' => false, 'kunci' => false, 'dihapus' => '2027-01-15 08:30:00'])
        ->and(DB::table('files')->whereIn('id', [$belum->id, $tetap->id])->orderBy('id')->get()->all())->toEqual($semula)
        ->and(bukaUjiHapus($belum) === $this->isi)->toBeTrue()
        ->and(bukaUjiHapus($tetap) === $this->isi)->toBeTrue()
        ->and(logUjiHapus())->toBe('');
});

it('melanjutkan putaran yang mati setelah isinya dihapus', function (bool $adaLain) {
    $terputus = [hapusUjiHapus(), simpanUjiHapus(now()->addMinute())];
    $adaLain && simpanUjiHapus();
    $this->travel(2)->minutes();
    foreach ($terputus as $file) {
        unlink("{$this->disk}/{$file->uuid}");
    }

    expect(bersihkanUjiHapus())->toBe([0, 'Berkas dibersihkan: 2. Gagal: 0.'])
        ->and(array_column(array_map(keadaanUjiHapus(...), $terputus), 'kunci'))->toBe([false, false]);
})->with(['ada berkas lain' => true, 'tanpa berkas lain' => false]);

it('melewati berkas yang gagal, mencatatnya sekali, dan mengulangnya di putaran berikutnya', function () {
    $file = [hapusUjiHapus(), hapusUjiHapus(), hapusUjiHapus()];
    $jalur = "{$this->disk}/{$file[1]->uuid}";
    // Folder tidak bisa dihapus dengan unlink(), juga oleh root.
    unlink($jalur);
    mkdir($jalur);

    expect(bersihkanUjiHapus())->toBe([1, 'Berkas dibersihkan: 2. Gagal: 1.'])
        ->and(array_column(array_map(keadaanUjiHapus(...), $file), 'kunci'))->toBe([false, true, false])
        ->and(substr_count(logUjiHapus(), 'ERROR'))->toBe(1)
        ->and(logUjiHapus())->toContain('isinya tidak bisa dihapus dari disk. {"uuid":"'.$file[1]->uuid.'"}')
        ->not->toContain($this->folder)->not->toContain('unlink')->not->toContain($file[1]->wrapped_key);

    rmdir($jalur);
    expect(bersihkanUjiHapus())->toBe([0, 'Berkas dibersihkan: 1. Gagal: 0.']);
});

it('melanjutkan ke berkas lain bila barisnya tidak bisa diubah', function () {
    // Keluar dari transaksi RefreshDatabase, yang lalu mengosongkan database sebelum tes berikutnya.
    DB::rollBack();
    DB::connection()->setTransactionManager(new DatabaseTransactionsManager);
    $this->pengguna = User::factory()->create();
    [$gagal, $lain] = [hapusUjiHapus(), hapusUjiHapus()];
    DB::statement("alter table files add constraint uji_hapus_tolak check (id <> {$gagal->id} or wrapped_key is not null)");

    expect(bersihkanUjiHapus())->toBe([1, 'Berkas dibersihkan: 1. Gagal: 1.'])
        // Isi di disk sudah hilang lebih dulu, dan kuncinya masih menandai pekerjaan yang belum selesai.
        ->and(keadaanUjiHapus($gagal))->toBe(['disk' => false, 'kunci' => true, 'dihapus' => '2027-01-15 08:30:00'])
        ->and(keadaanUjiHapus($lain)['kunci'])->toBeFalse()
        ->and(logUjiHapus())->toContain('barisnya tidak bisa diubah. {"uuid":"'.$gagal->uuid.'"}')->not->toContain('uji_hapus_tolak');

    DB::statement('alter table files drop constraint uji_hapus_tolak');
    expect(bersihkanUjiHapus())->toBe([0, 'Berkas dibersihkan: 1. Gagal: 0.']);
});

it('tidak mengosongkan kunci selama disknya tidak bisa dijangkau', function (Closure $lepaskan, string $alasan) {
    $dihapus = hapusUjiHapus();
    simpanUjiHapus();
    rename($this->disk, "{$this->folder}/terlepas");
    Storage::forgetDisk('berkas');
    $lepaskan->call($this);

    expect(bersihkanUjiHapus())->toBe([1, 'Berkas dibersihkan: 0. Gagal: 1.'])
        ->and(keadaanUjiHapus($dihapus)['kunci'])->toBeTrue()
        ->and(logUjiHapus())->toContain("{$alasan}. {\"uuid\":\"{$dihapus->uuid}\"}")->not->toContain($this->folder);

    is_dir($this->disk) ? rmdir($this->disk) : unlink($this->disk);
    rename("{$this->folder}/terlepas", $this->disk);
    expect(bersihkanUjiHapus())->toBe([0, 'Berkas dibersihkan: 1. Gagal: 0.'])
        ->and(keadaanUjiHapus($dihapus)['disk'])->toBeFalse();
})->with([
    'terlepas, tinggal folder kosong' => [fn () => mkdir($this->disk), 'disk berkas tidak bisa dijangkau'],
    'foldernya tidak bisa dibuat' => [fn () => touch($this->disk), 'isinya tidak bisa dihapus dari disk'],
]);

it('tidak melewatkan baris saat jumlahnya lebih dari satu tahap', function () {
    // Tanpa isi di disk, seperti sisa putaran yang terputus.
    DB::statement("insert into files (uuid, owner_type, type, size, wrapped_key, uploader_id, deleted_at)
        select gen_random_uuid(), 'fiktif', 'application/pdf', 1, 'kunci-fiktif', 1, now() from generate_series(1, 1201)");

    expect(bersihkanUjiHapus())->toBe([0, 'Berkas dibersihkan: 1201. Gagal: 0.'])
        ->and(DB::table('files')->whereNotNull('wrapped_key')->count())->toBe(0);
});

it('tetap benar bila di tengahnya ada proses lain', function (Closure $sela) {
    $file = [hapusUjiHapus(), hapusUjiHapus()];
    simpanUjiHapus();
    selaUjiHapus(fn () => $sela($file[0]));

    expect(bersihkanUjiHapus()[0])->toBe(0)
        ->and(array_map(keadaanUjiHapus(...), $file))->each->toBe(['disk' => false, 'kunci' => false, 'dihapus' => '2027-01-15 08:30:00'])
        ->and(logUjiHapus())->toBe('');
})->with([
    'putaran lain' => [fn () => expect(bersihkanUjiHapus()[0])->toBe(0)],
    'kunci dibungkus ulang' => [fn (File $file) => DB::table('files')->where('id', $file->id)->update(['wrapped_key' => 'kunci-baru-fiktif'])],
]);

it('membiarkan unduhan yang sudah dimulai selesai', function () {
    $file = simpanUjiHapus();
    $dibuka = app(FileVault::class)->open($file->uuid, $this->pengguna);

    app(FileVault::class)->delete($file->uuid);
    bersihkanUjiHapus();

    expect(keadaanUjiHapus($file)['disk'])->toBeFalse()
        ->and(implode('', iterator_to_array($dibuka->chunks)) === $this->isi)->toBeTrue();
});

it('dijadwalkan sekali setiap jam, dengan kunci yang lepas sebelum putaran berikutnya', function () {
    $jadwal = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event): bool => str_contains((string) $event->command, 'berkas:bersihkan')));

    expect($jadwal)->toHaveCount(1)
        ->and($jadwal[0]->expression)->toBe('0 * * * *')
        ->and($jadwal[0]->withoutOverlapping)->toBeTrue()
        ->and($jadwal[0]->expiresAt)->toBeLessThan(60);
});
