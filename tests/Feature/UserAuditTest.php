<?php

// Nama, email, password, dan rahasia di sini karangan.

use App\Models\User;
use App\Modules\Core\Exceptions\AuditFailed;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;

class JobUjiPengguna implements ShouldQueue
{
    use Queueable;

    public function __construct(public User $pengguna) {}
}

/** Pengguna yang pembuatannya tidak dicatat, supaya tes hanya melihat kejadian sesudahnya. */
function penggunaUji(array $isi = []): User
{
    return User::factory()->createQuietly(['name' => 'Siti Fiktif', 'email' => 'siti@contoh.test', ...$isi])->fresh();
}

/** @return list<string> */
function kejadianPengguna(): array
{
    return DB::table('audits')->orderBy('id')->pluck('event')->all();
}

/** Setiap nilai kolom sensitif yang pernah tersimpan, seperti yang ada di database. */
function nilaiRahasia(User $user): array
{
    $baris = (array) DB::table('users')->find($user->id);

    return array_filter(array_intersect_key($baris, array_flip(['name', 'email', 'password', 'remember_token',
        'app_authentication_secret', 'app_authentication_recovery_codes'])));
}

/** Nilai yang ditemukan di seluruh kolom semua baris `audits`, atau di teks lain. */
function bocorPengguna(array $nilai, ?string $teks = null): array
{
    $teks ??= (string) DB::scalar("select string_agg(audits::text, ' ') from audits");

    // Teks JSON memberi garis miring balik di depan `/`, yang banyak dipakai hash dan ciphertext.
    return array_values(array_filter($nilai, fn (string $n): bool => str_contains(stripslashes($teks), $n) || str_contains($teks, $n)));
}

test('perubahan nama dan email mencatat kolom, pelaku, waktu, dan IP tanpa nilainya', function () {
    $this->freezeSecond();
    [$pelaku, $user] = [User::factory()->createQuietly(), penggunaUji()];
    Route::get('/uji', fn () => $user->update(['name' => 'Siti Baru', 'email' => 'baru@contoh.test']) ? 'ok' : '');

    $this->actingAs($pelaku)->withServerVariables(['REMOTE_ADDR' => '192.0.2.7'])->get('/uji')->assertOk();

    $samar = ['name' => '[BERUBAH]', 'email' => '[BERUBAH]'];
    $baris = DB::table('audits')->sole();
    expect((array) $baris)->toMatchArray(['event' => 'updated', 'user_type' => User::class, 'user_id' => $pelaku->id,
        'auditable_type' => User::class, 'auditable_id' => $user->id, 'ip_address' => '192.0.2.7'])
        ->and(json_decode($baris->old_values, true))->toEqual($samar)
        ->and(json_decode($baris->new_values, true))->toEqual($samar)
        ->and(now()->equalTo($baris->created_at))->toBeTrue()
        ->and(bocorPengguna(['Siti', 'contoh.test']))->toBe([]);
});

test('membuat dan menghapus pengguna tidak meninggalkan nama, email, atau rahasia', function () {
    $user = User::factory()->withAppAuthentication()->create(['name' => 'Siti Fiktif', 'email' => 'siti@contoh.test']);
    $rahasia = nilaiRahasia($user);
    $user->delete();

    $kolom = fn (string $sisi): array => array_keys(json_decode(DB::table('audits')->where($sisi, '!=', '{}')->sole()->{$sisi}, true));
    expect(kejadianPengguna())->toBe(['created', 'login_dua_langkah_dipasang', 'kode_pemulihan_dibuat', 'deleted'])
        ->and($kolom('new_values'))->toEqualCanonicalizing(['name', 'email', 'email_verified_at'])
        ->and($kolom('old_values'))->toEqualCanonicalizing(['name', 'email', 'email_verified_at'])
        ->and($rahasia)->toHaveCount(6)
        ->and(bocorPengguna([...$rahasia, 'Siti', 'contoh.test', 'password', 'remember_token', 'app_authentication']))->toBe([]);
});

test('mengganti password mencatat kejadiannya saja', function (Closure $isi) {
    $user = penggunaUji(['password' => 'sandi-lama-fiktif']);
    $lama = nilaiRahasia($user);
    $user->forceFill(['password' => $isi()])->save();

    $baris = DB::table('audits')->sole();
    expect([$baris->event, $baris->old_values, $baris->new_values])->toBe(['password_diganti', '{}', '{}'])
        ->and(Hash::check('sandi-baru-fiktif', $user->fresh()->password))->toBeTrue()
        ->and(bocorPengguna([...$lama, ...nilaiRahasia($user), 'sandi-']))->toBe([]);
})->with(['teks biasa' => [fn () => 'sandi-baru-fiktif'], 'sudah di-hash, seperti dari Filament' => [fn () => Hash::make('sandi-baru-fiktif')]]);

test('mengganti nama dan password sekaligus mencatat keduanya', function () {
    penggunaUji()->update(['name' => 'Siti Baru', 'password' => 'sandi-baru-fiktif']);

    expect(kejadianPengguna())->toBe(['updated', 'password_diganti'])
        ->and(json_decode(DB::table('audits')->where('event', 'updated')->sole()->new_values, true))->toBe(['name' => '[BERUBAH]']);
});

test('login dua langkah: memasang, memakai kode, membuat ulang, dan mencabut bisa dibedakan', function () {
    $filament = AppAuthentication::make()->recoverable();
    $user = penggunaUji();
    $rahasia = [];
    $catat = function (Closure $ubah) use ($user, &$rahasia): array {
        $sebelum = count(kejadianPengguna());
        $ubah();
        array_push($rahasia, ...array_values(nilaiRahasia($user)));

        return array_slice(kejadianPengguna(), $sebelum);
    };
    $pasang = function (string $rahasia, array $kode) use ($filament, $user): void {
        $filament->saveSecret($user, $rahasia);
        $filament->saveRecoveryCodes($user, $kode);
    };

    expect($catat(fn () => $pasang('RAHASIAFIKTIF234', ['kode-fiktif-1', 'kode-fiktif-2'])))->toBe(['login_dua_langkah_dipasang', 'kode_pemulihan_dibuat'])
        ->and($catat(fn () => $filament->verifyRecoveryCode('kode-salah', $user)))->toBe([])
        ->and($catat(fn () => $filament->verifyRecoveryCode('kode-fiktif-1', $user)))->toBe(['kode_pemulihan_dipakai'])
        ->and($catat(fn () => $filament->verifyRecoveryCode('kode-fiktif-2', $user)))->toBe(['kode_pemulihan_dipakai'])
        ->and($catat(fn () => $filament->saveRecoveryCodes($user, ['kode-fiktif-3'])))->toBe(['kode_pemulihan_dibuat'])
        ->and($catat(fn () => $pasang('RAHASIAFIKTIF567', ['kode-fiktif-4'])))->toBe(['login_dua_langkah_dipasang', 'kode_pemulihan_dibuat'])
        ->and($catat(fn () => $filament->saveRecoveryCodes($user, null)))->toBe(['kode_pemulihan_dihapus'])
        ->and($catat(function () use ($filament, $user) {
            $filament->saveRecoveryCodes($user, ['kode-fiktif-5']);
            $filament->saveSecret($user, null);
            $filament->saveRecoveryCodes($user, null);
        }))->toBe(['kode_pemulihan_dibuat', 'login_dua_langkah_dicabut'])
        ->and($catat(fn () => $filament->saveRecoveryCodes($user, [])))->toBe([])
        ->and(DB::table('audits')->where('old_values', '!=', '{}')->orWhere('new_values', '!=', '{}')->count())->toBe(0)
        ->and(bocorPengguna([...$rahasia, 'RAHASIAFIKTIF', 'kode-fiktif', 'app_authentication']))->toBe([]);
});

test('mencabut login dua langkah tetap bisa saat rahasia lamanya tidak bisa dibuka', function () {
    $user = penggunaUji();
    DB::table('users')->update(['app_authentication_secret' => 'rusak', 'app_authentication_recovery_codes' => 'rusak']);
    $user->refresh()->forceFill(['app_authentication_secret' => null, 'app_authentication_recovery_codes' => null])->save();

    expect(kejadianPengguna())->toBe(['login_dua_langkah_dicabut']);
});

test('login, logout, dan updated_at saja tidak menambah baris', function () {
    $user = penggunaUji(['password' => 'sandi-lama-fiktif', 'remember_token' => null]);

    expect(Auth::attempt(['email' => $user->email, 'password' => 'sandi-lama-fiktif'], remember: true))->toBeTrue();
    $token = $user->fresh()->remember_token;
    Auth::logout();
    $user->refresh()->touch();

    expect($token)->not->toBeEmpty()
        ->and($user->remember_token)->not->toBe($token)
        ->and(kejadianPengguna())->toBe([]);
});

test('hash ulang saat login tidak tercatat sebagai pergantian password', function () {
    $usang = Hash::make('sandi-lama-fiktif', ['rounds' => 5]);
    $user = penggunaUji();
    $pasangUsang = fn () => DB::table('users')->update(['password' => $usang]);

    $pasangUsang();
    expect(Auth::attempt(['email' => $user->email, 'password' => 'sandi-lama-fiktif']))->toBeTrue()
        ->and($user->fresh()->password)->not->toBe($usang)
        ->and(kejadianPengguna())->toBe(['password_dihash_ulang']);

    // Pergantian sungguhan sesudah login, dengan objek yang sama.
    Auth::user()->update(['password' => 'sandi-baru-fiktif']);
    expect(kejadianPengguna())->toBe(['password_dihash_ulang', 'password_diganti']);

    // Hash-nya usang, tetapi yang menggantinya bukan proses login: misalnya admin atau reset lewat email.
    $pasangUsang();
    $user->refresh()->update(['password' => 'sandi-lain-fiktif']);
    expect(array_slice(kejadianPengguna(), 2))->toBe(['password_diganti']);
});

test('kejadian dan perubahannya batal bersama', function () {
    // Id ini melanggar batas di tabel audits, sehingga penulisan kejadiannya gagal.
    $user = penggunaUji(['id' => 9971030303030003]);

    expect(fn () => $user->update(['password' => 'sandi-baru-fiktif']))->toThrow(AuditFailed::class)
        ->and(Hash::check('password', DB::table('users')->sole()->password))->toBeTrue()
        ->and(kejadianPengguna())->toBe([]);
});

test('log dan antrean tidak memuat rahasia', function () {
    $log = tempnam(sys_get_temp_dir(), 'uji-audit');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $log, 'queue.default' => 'database',
        'audit.queue' => ['enable' => true, 'connection' => 'database']]);
    $gagal = penggunaUji(['id' => 9971030303030003, 'email' => 'gagal@contoh.test']);
    $user = penggunaUji();
    $isi = ['name' => 'Siti Baru', 'password' => 'sandi-baru-fiktif', 'app_authentication_secret' => 'RAHASIAFIKTIF234', 'app_authentication_recovery_codes' => ['kode-fiktif-1']];

    $user->forceFill($isi)->save();
    expect(DB::table('jobs')->count())->toBe(0);
    dispatch(new JobUjiPengguna($user));
    Route::get('/uji', fn () => $gagal->forceFill($isi)->save());
    $this->get('/uji')->assertInternalServerError();

    [$catatan, $antrean] = [(string) file_get_contents($log), (string) DB::table('jobs')->sole()->payload];
    unlink($log);
    $rahasia = [...nilaiRahasia($user), ...nilaiRahasia($gagal), $gagal->password, 'Siti', 'contoh.test', 'sandi-', 'RAHASIAFIKTIF', 'kode-fiktif', 'eyJpdiI6'];
    expect($catatan)->toContain('AuditFailed')
        ->and($antrean)->toContain('JobUjiPengguna')
        ->and(bocorPengguna($rahasia, $catatan))->toBe([])
        ->and(bocorPengguna($rahasia, $antrean))->toBe([]);
});
