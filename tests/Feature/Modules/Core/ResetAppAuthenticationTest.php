<?php

// Perintah core:reset-dua-langkah, lewat jalur terminal dan login sungguhan. Nama, email, dan password di sini karangan.

use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Models\User;
use App\Modules\Core\Actions\ResetAppAuthentication;
use App\Modules\Core\Enums\AuditEvent;
use App\Modules\Core\Enums\ResetReason;
use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication as SetUpPage;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Feature\PeramburUji;

// Laravel mematikan event perintah artisan selama tes, padahal nama perintahnya dicatat dari sana.
uses(WithConsoleEvents::class);

beforeEach(function () {
    // Jawabannya dibaca dari teks, bukan dari terminal.
    QuestionHelper::disableStty();

    $this->user = User::factory()->withRole()->withAppAuthentication()->createQuietly([
        'name' => 'Siti Fiktif', 'email' => 'siti@contoh.test',
        'app_authentication_recovery_codes' => [Hash::make('kode-pemulihan-lama')],
    ]);
    $this->pelaku = User::factory()->createQuietly(['name' => 'Budi Fiktif', 'email' => 'budi@contoh.test']);

    /** @return array{int, string} kode keluar dan seluruh keluarannya */
    $this->jalankan = function (array $jawaban, array $argumen = []): array {
        $masukan = new ArrayInput(['command' => 'core:reset-dua-langkah', 'email' => 'siti@contoh.test', ...$argumen]);
        fwrite($aliran = fopen('php://memory', 'r+'), implode('', array_map(fn (string $baris) => $baris.PHP_EOL, $jawaban)));
        rewind($aliran);
        $masukan->setStream($aliran);

        return [app(Kernel::class)->handle($masukan, $keluaran = new BufferedOutput), $keluaran->fetch()];
    };
    /** Reset yang berhasil. Mengembalikan password sementaranya. */
    $this->reset = function (): string {
        [$status, $keluaran] = ($this->jalankan)(['budi@contoh.test', 'hp_hilang', 'yes']);
        expect($status)->toBe(0)->and(preg_match('/Password sementara: (\S+)/', $keluaran, $temuan))->toBe(1);

        return $temuan[1];
    };
    $this->isiTabel = fn (): array => DB::table('users')->orderBy('id')->get()->toArray();
});

/** Memasang perangkat baru di halaman pemasangan, dan mengembalikan rahasianya. */
function pasangPerangkatBaru(PeramburUji $browser, string $password): string
{
    $browser->buka(PeramburUji::PEMASANGAN)->assertOk();
    $browser->panggil(SetUpPage::class, 'mountAction', [], ['setUpAppAuthentication', [], ['schemaComponent' => 'content.app']]);
    $argumen = json_decode($browser->snapshot[SetUpPage::class], true)['data']['mountedActions'][0][0][0]['arguments'][0];
    $rahasia = decrypt($argumen['encrypted'])['secret'];
    $browser->panggil(SetUpPage::class, 'callMountedAction', $browser->isianTombol(['code' => PeramburUji::kode($rahasia), 'password' => $password]));

    return $rahasia;
}

test('sesudah reset hanya password sementara yang berlaku, dan hanya membuka halaman pemasangan', function () {
    $sementara = ($this->reset)();

    $lama = new PeramburUji($this);
    $lama->isiPassword('siti@contoh.test');
    expect($lama->galat(Login::class))->toHaveKey('data.email')
        ->and($lama->sudahMasuk())->toBeFalse();

    $browser = new PeramburUji($this);
    $browser->isiPassword('siti@contoh.test', $sementara)->assertJsonPath('components.0.effects.redirect', url('/admin'));
    foreach (['/admin', '/admin/profile', '/berkas/'.fake()->uuid()] as $alamat) {
        $browser->buka($alamat)->assertRedirect(PeramburUji::PEMASANGAN);
    }
    $browser->buka(PeramburUji::PEMASANGAN)->assertOk();
});

test('kode dari perangkat lama dan kode pemulihan lama ditolak', function () {
    $rahasiaLama = $this->user->getAppAuthenticationSecret();
    $sementara = ($this->reset)();
    expect([$this->user->fresh()->getAppAuthenticationSecret(), $this->user->fresh()->getAppAuthenticationRecoveryCodes()])->toBe([null, null]);

    $browser = new PeramburUji($this);
    $browser->isiPassword('siti@contoh.test', $sementara);
    $rahasiaBaru = pasangPerangkatBaru($browser, $sementara);
    expect($browser->sudahMasuk())->toBeTrue();

    $lain = new PeramburUji($this, '198.51.100.7');
    $lain->isiPassword('siti@contoh.test', $sementara);
    $lain->isiKode(PeramburUji::kode($rahasiaLama));
    expect($lain->galat(Login::class))->toHaveKey('data.multiFactor.app.code');
    $lain->isiPassword('siti@contoh.test', $sementara);
    $lain->isiKodePemulihan('kode-pemulihan-lama');
    expect($lain->sudahMasuk())->toBeFalse();

    // Penolakan di atas bukan karena loginnya memang tidak bisa dipakai.
    $lain->isiPassword('siti@contoh.test', $sementara);
    $lain->isiKode(PeramburUji::kode($rahasiaBaru, 1));
    expect($lain->sudahMasuk())->toBeTrue();
});

test('sesi yang terbuka saat reset tidak bisa dipakai lagi, tanpa mengenai akun lain', function (Closure $pakai) {
    $browser = new PeramburUji($this)->masuk($this->user);
    $browserLain = new PeramburUji($this)->masuk(User::factory()->withRole()->withAppAuthentication()->create());
    $browser->buka('/admin/profile')->assertOk();
    ($this->reset)();

    $pakai($browser)->assertRedirect('/admin/login');
    // Sesinya benar-benar habis, bukan hanya ditolak sekali.
    $browser->buka('/admin')->assertRedirect('/admin/login');
    expect($browserLain->sudahMasuk())->toBeTrue();
})->with([
    'panel' => [fn (PeramburUji $browser) => $browser->buka('/admin')],
    'halaman pemasangan' => [fn (PeramburUji $browser) => $browser->buka(PeramburUji::PEMASANGAN)],
    'halaman yang sudah terbuka' => [fn (PeramburUji $browser) => $browser->panggil(EditProfile::class, 'save')],
    'berkas' => [fn (PeramburUji $browser) => $browser->buka('/berkas/'.fake()->uuid())],
]);

test('login yang sedang menunggu kode saat reset tidak bisa diteruskan', function () {
    $browser = new PeramburUji($this);
    $browser->isiPassword('siti@contoh.test');
    ($this->reset)();
    $browser->isiKode(PeramburUji::kode($this->user));

    expect($browser->sudahMasuk())->toBeFalse()
        ->and($browser->buka(PeramburUji::PEMASANGAN)->isOk())->toBeFalse();
});

test('cookie "ingat saya" dari sebelum reset tidak membuat sesi baru', function () {
    // Halaman login tidak membuat cookie ini, tetapi Laravel tetap menerimanya.
    $nama = Auth::guard()->getRecallerName();
    $isi = implode('|', [$this->user->id, $this->user->getRememberToken(), Auth::guard()->hashPasswordForCookie($this->user->password)]);
    $alihan = function () use ($nama, $isi): ?string {
        $browser = new PeramburUji($this);
        $browser->cookie[$nama] = Crypt::encryptString(CookieValuePrefix::create($nama, Crypt::getKey()).$isi);

        return $browser->buka('/admin')->headers->get('Location');
    };

    expect($alihan())->toBeNull();
    ($this->reset)();
    expect($alihan())->toBe(url('/admin/login'))
        ->and($this->user->fresh()->getRememberToken())->not->toBe($this->user->getRememberToken());
});

test('perintah yang tidak lengkap ditolak tanpa mengubah apa pun', function (array $jawaban, array $argumen, string $pesan) {
    Exceptions::fake();
    $semula = ($this->isiTabel)();
    [$status, $keluaran] = ($this->jalankan)($jawaban, $argumen);

    expect($status)->toBe(1)
        ->and($keluaran)->toContain($pesan)->not->toContain('Password sementara', 'contoh.test', 'Fiktif')
        ->and(($this->isiTabel)())->toEqual($semula)
        ->and(DB::table('audits')->count())->toBe(0);
    // Yang diketik di pertanyaan alasan bisa memuat data kesehatan, jadi tidak boleh sampai ke log.
    Exceptions::assertNothingReported();
})->with([
    'pengguna tidak terdaftar' => [['budi@contoh.test', 'hp_hilang', 'yes'], ['email' => 'tidak-ada@contoh.test'], 'tidak terdaftar'],
    'pelaku tidak terdaftar' => [['tidak-ada@contoh.test', 'hp_hilang', 'yes'], [], 'tidak terdaftar'],
    'pelaku kosong' => [['', 'hp_hilang', 'yes'], [], 'tidak terdaftar'],
    'alasan kosong' => [['budi@contoh.test', ''], [], 'Alasan wajib dipilih'],
    'alasan di luar daftar' => [['budi@contoh.test', 'Siti sedang sakit'], [], 'Alasan wajib dipilih'],
    'tidak dikonfirmasi' => [['budi@contoh.test', 'hp_hilang', 'no'], [], 'Dibatalkan'],
    'konfirmasi kosong' => [['budi@contoh.test', 'hp_hilang', ''], [], 'Dibatalkan'],
    'tanpa tanya jawab' => [[], ['--no-interaction' => true], 'tidak terdaftar'],
]);

test('reset tercatat dengan pelaku dan alasannya, tanpa rahasia', function () {
    $this->freezeSecond();
    $rahasia = array_filter((array) DB::table('users')->find($this->user->id, ['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes']));
    $rahasia[] = $this->user->getAppAuthenticationSecret();
    array_push($rahasia, ...$this->user->getAppAuthenticationRecoveryCodes());
    $rahasia[] = ($this->reset)();
    $baru = $this->user->fresh();
    array_push($rahasia, $baru->password, $baru->getRememberToken());

    $audits = DB::table('audits')->orderBy('id')->get();
    expect($audits->map(fn (object $audit): array => [$audit->event, json_decode($audit->old_values, true), json_decode($audit->new_values, true)])->all())->toEqual([
        ['password_diganti', [], []],
        ['login_dua_langkah_dicabut', [], []],
        ['login_dua_langkah_direset', [], ['alasan' => 'hp_hilang', 'pelaku_diakui' => $this->pelaku->id]],
    ])->and($audits->map(fn (object $audit): array => [$audit->context, $audit->auditable_id, $audit->user_id])->unique()->all())->toBe([['core:reset-dua-langkah', $this->user->id, null]])
        ->and($audits->every(fn (object $audit): bool => now()->equalTo($audit->created_at)))->toBeTrue();

    // Teks JSON memberi garis miring balik di depan `/`, yang banyak dipakai hash dan ciphertext.
    $isi = stripslashes($audits->toJson(JSON_UNESCAPED_SLASHES));
    expect($rahasia)->toHaveCount(9)
        ->and(array_values(array_filter([...$rahasia, 'Fiktif', 'contoh.test'], fn (string $nilai): bool => str_contains($isi, $nilai))))->toBe([]);
});

test('email dirapikan, dan alasan bisa dipilih dari teksnya', function () {
    [$status, $keluaran] = ($this->jalankan)([' BUDI@Contoh.test ', ResetReason::DeviceBroken->label(), 'yes'], ['email' => ' SITI@Contoh.test ']);

    expect($status)->toBe(0)
        ->and($keluaran)->not->toContain('contoh.test', 'Fiktif')
        ->and(json_decode(DB::table('audits')->where('event', AuditEvent::AppAuthenticationReset->value)->sole()->new_values, true))
        ->toEqual(['alasan' => 'hp_rusak', 'pelaku_diakui' => $this->pelaku->id]);
});

test('reset bisa diulang bila password sementaranya hilang', function () {
    [$pertama, $kedua] = [($this->reset)(), ($this->reset)()];
    $password = $this->user->fresh()->password;

    expect(Hash::check($pertama, $password))->toBeFalse()
        ->and(Hash::check($kedua, $password))->toBeTrue()
        ->and(DB::table('audits')->where('event', 'login_dua_langkah_direset')->count())->toBe(2);
});

test('akun yang ditutup tetap tertutup, dan perannya tidak berubah', function () {
    $this->user->forceFill(['closed_at' => now()])->saveQuietly();
    $browser = new PeramburUji($this);
    $browser->isiPassword('siti@contoh.test', ($this->reset)());

    expect($browser->sudahMasuk())->toBeFalse()
        ->and($this->user->fresh()->closed_at)->not->toBeNull()
        ->and($this->user->fresh()->getRoleNames()->all())->toBe(['Peran Fiktif']);
});

test('reset batal seluruhnya bila pencatatannya gagal', function () {
    $semula = ($this->isiTabel)();
    // Hanya catatan terakhir yang gagal, sesudah perubahan pengguna dan dua catatan lainnya ditulis.
    DB::connection()->beforeExecuting(function (string $sql, array $isi): void {
        if (in_array(AuditEvent::AppAuthenticationReset->value, $isi, true)) {
            throw new RuntimeException('pencatatan gagal');
        }
    });

    expect(fn () => app(ResetAppAuthentication::class)->handle($this->user, $this->pelaku, ResetReason::DeviceLost))->toThrow(RuntimeException::class, 'pencatatan gagal')
        ->and(($this->isiTabel)())->toEqual($semula)
        ->and(DB::table('audits')->count())->toBe(0);
});
