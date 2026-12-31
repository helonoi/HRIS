<?php

// Akun yang ditutup dan dibuka lagi, lewat login sungguhan. Akses `/berkas`-nya diuji di FileLoginTest. Nama dan email di sini karangan.

use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Models\User;
use App\Modules\Core\Actions\SwitchAccount;
use App\Modules\Core\Exceptions\AuditFailed;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\PeramburUji;

// Laravel mematikan event perintah artisan selama tes, padahal nama perintahnya dicatat dari sana.
uses(WithConsoleEvents::class);

beforeEach(function () {
    $this->user = User::factory()->withRole()->withAppAuthentication()->createQuietly(['name' => 'Siti Fiktif', 'email' => 'siti@contoh.test']);
    $this->tutup = fn (string $email = 'siti@contoh.test'): int => Artisan::call('core:tutup-akun', ['email' => $email]);
    $this->buka = fn (string $email = 'siti@contoh.test'): int => Artisan::call('core:buka-akun', ['email' => $email]);
    /** @return list<string> */
    $this->kejadian = fn (): array => DB::table('audits')->orderBy('id')->pluck('event')->all();
});

test('sesi yang terbuka berhenti di permintaan berikutnya, tanpa mengenai akun lain', function () {
    $lain = User::factory()->withRole()->withAppAuthentication()->create();
    [$browser, $browserLain] = [new PeramburUji($this)->masuk($this->user), new PeramburUji($this)->masuk($lain)];
    $browser->buka('/admin/profile')->assertOk();

    expect(($this->tutup)())->toBe(0);

    // Halaman yang sudah terbuka lebih dulu, lalu halaman baru.
    $browser->panggil(EditProfile::class, 'save', [
        'data.password' => 'password-baru', 'data.passwordConfirmation' => 'password-baru', 'data.currentPassword' => 'password',
    ])->assertRedirect('/admin/login');
    $browser->buka('/admin')->assertRedirect('/admin/login');
    $browser->buka('/admin/login')->assertOk();

    expect(Hash::check('password', $this->user->fresh()->password))->toBeTrue()
        ->and($browserLain->sudahMasuk())->toBeTrue();
});

test('login ditolak dengan pesan yang sama seperti password salah', function () {
    $pesan = function (string $email, string $password): array {
        $browser = new PeramburUji($this);
        $browser->isiPassword($email, $password)->assertOk();

        return $browser->galat(Login::class);
    };
    $salah = $pesan('siti@contoh.test', 'password-salah');
    ($this->tutup)();

    expect($salah)->toBe(['data.email' => ['Kredensial yang diberikan tidak dapat ditemukan.']])
        ->and($pesan('siti@contoh.test', 'password'))->toBe($salah)
        ->and($pesan('tidak-ada@contoh.test', 'password'))->toBe($salah);
});

test('akun yang ditutup di antara password dan kode login dua langkah tidak bisa masuk', function () {
    $browser = new PeramburUji($this);
    $browser->isiPassword($this->user->email);
    ($this->tutup)();
    $browser->isiKode(PeramburUji::kode($this->user));

    expect($browser->sudahMasuk())->toBeFalse();
});

test('cookie "ingat saya" tidak membuka akun yang ditutup', function () {
    // Halaman login tidak membuat cookie ini, tetapi Laravel tetap menerimanya.
    $nama = Auth::guard()->getRecallerName();
    $isi = implode('|', [$this->user->id, $this->user->getRememberToken(), Auth::guard()->hashPasswordForCookie($this->user->password)]);
    $masuk = function () use ($nama, $isi): bool {
        $browser = new PeramburUji($this);
        $browser->cookie[$nama] = Crypt::encryptString(CookieValuePrefix::create($nama, Crypt::getKey()).$isi);

        return $browser->sudahMasuk();
    };

    expect($masuk())->toBeTrue();
    ($this->tutup)();
    expect($masuk())->toBeFalse();
});

test('akun yang dibuka lagi bisa login dengan peran yang sama', function () {
    expect(($this->tutup)(' SITI@Contoh.test '))->toBe(0)
        ->and($this->user->fresh()->closed_at)->not->toBeNull()
        ->and(($this->buka)(' SITI@Contoh.test '))->toBe(0)
        ->and($this->user->fresh()->closed_at)->toBeNull()
        ->and($this->user->fresh()->getRoleNames()->all())->toBe(['Peran Fiktif'])
        ->and(new PeramburUji($this)->masuk($this->user)->sudahMasuk())->toBeTrue();
});

test('perintah mencatat kejadiannya sekali, tanpa email', function () {
    $this->freezeSecond();
    $keluaran = '';

    foreach ([$this->tutup, $this->tutup, $this->buka, $this->buka] as $urutan => $perintah) {
        $this->travel(1)->hours();
        expect($perintah())->toBe(0);
        $keluaran .= Artisan::output();
        // Menutup dua kali tidak menggeser waktu tutupnya.
        $urutan === 1 && expect($this->user->fresh()->closed_at->equalTo(now()->subHour()))->toBeTrue();
    }

    expect($keluaran)->toContain('sudah tertutup', 'sudah terbuka')->not->toContain('contoh.test', 'Siti')
        ->and(DB::table('audits')->orderBy('id')->get()->map(fn (object $audit): array => [
            $audit->event, $audit->context, $audit->user_id, $audit->auditable_id, $audit->old_values, $audit->new_values,
        ])->all())->toBe([
            ['akun_ditutup', 'core:tutup-akun', null, $this->user->id, '{}', '{}'],
            ['akun_dibuka', 'core:buka-akun', null, $this->user->id, '{}', '{}'],
        ]);
});

test('email yang tidak terdaftar gagal tanpa perubahan', function (string $perintah) {
    User::factory()->closed()->createQuietly();
    $semula = DB::table('users')->orderBy('id')->get()->toArray();

    expect(Artisan::call($perintah, ['email' => 'budi@contoh.test']))->toBe(1)
        ->and(Artisan::output())->toContain('tidak terdaftar')->not->toContain('budi', 'contoh.test')
        ->and(DB::table('users')->orderBy('id')->get()->toArray())->toEqual($semula)
        ->and(($this->kejadian)())->toBe([]);
})->with(['core:tutup-akun', 'core:buka-akun']);

test('penutupan batal bila pencatatannya gagal', function () {
    // Id ini melanggar batas di tabel audits, sehingga penulisan kejadiannya gagal.
    $user = User::factory()->createQuietly(['id' => 9971030303030003]);

    expect(fn () => app(SwitchAccount::class)->handle($user, open: false))->toThrow(AuditFailed::class)
        ->and($user->fresh()->closed_at)->toBeNull();
});

test('perubahan dari jalur lain juga tercatat', function () {
    $this->user->forceFill(['closed_at' => now()])->save();
    $this->user->forceFill(['closed_at' => null, 'password' => 'password-baru'])->save();
    User::factory()->create(['closed_at' => null]);
    User::factory()->closed()->create();

    expect(($this->kejadian)())->toBe(['akun_ditutup', 'password_diganti', 'akun_dibuka', 'created', 'created', 'akun_ditutup']);
});
