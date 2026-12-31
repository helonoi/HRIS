<?php

// Pengaman login di `/berkas`, lewat login sungguhan. Isi, hak akses, dan catatannya diuji di FileOpenTest.

use App\Filament\Auth\EditProfile;
use App\Models\User;
use App\Modules\Core\Actions\SwitchAccount;
use App\Modules\Core\Contracts\FileVault;
use App\Modules\Core\Models\File;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File as Berkas;
use Illuminate\Support\Facades\Gate;
use Tests\Feature\PeramburUji;

/** Model pemilik buatan, dengan policy di bawah. */
final class PemilikUjiLoginBerkas extends Model {}

/** Mengizinkan semua pengguna, supaya yang menolak hanya pengaman loginnya. */
final class PolicyUjiLoginBerkas
{
    public function openFile(User $user, File $file): bool
    {
        return true;
    }
}

beforeEach(function () {
    $this->folder = sys_get_temp_dir().'/hris-login-berkas-uji-'.bin2hex(random_bytes(8));
    mkdir($this->folder);
    file_put_contents("{$this->folder}/sumber", "%PDF-1.7\nisi karangan\n%%EOF\n");
    config([
        'filesystems.disks.berkas.root' => "{$this->folder}/disk",
        'filesystems.encryption.key' => 'base64:'.base64_encode(random_bytes(32)),
    ]);
    Gate::policy(PemilikUjiLoginBerkas::class, PolicyUjiLoginBerkas::class);

    $this->user = User::factory()->withRole()->withAppAuthentication()->create();
    $this->uuid = app(FileVault::class)->store("{$this->folder}/sumber", PemilikUjiLoginBerkas::class, $this->user)->uuid;
});

afterEach(fn () => Berkas::deleteDirectory($this->folder));

dataset('alamat login berkas', ['lihat' => '', 'unduh' => '/unduh']);

test('pengguna tanpa login dua langkah diarahkan ke halaman pemasangan tanpa catatan', function (string $akhiran) {
    $browser = new PeramburUji($this);
    $browser->isiPassword(User::factory()->withRole()->create()->email);

    $browser->buka("/berkas/{$this->uuid}{$akhiran}")->assertRedirect(PeramburUji::PEMASANGAN);
    // Berkas yang tidak ada dijawab sama, supaya tidak ketahuan mana yang ada.
    $browser->buka('/berkas/'.fake()->uuid().$akhiran)->assertRedirect(PeramburUji::PEMASANGAN);

    expect(DB::table('access_logs')->count())->toBe(0);
})->with('alamat login berkas');

test('pengguna yang login dengan dua langkah bisa membuka berkas', function (string $akhiran) {
    new PeramburUji($this)->masuk($this->user)->buka("/berkas/{$this->uuid}{$akhiran}")->assertOk();

    expect(DB::table('access_logs')->pluck('user_id')->all())->toBe([$this->user->id]);
})->with('alamat login berkas');

test('login dua langkah yang dicabut langsung menutup berkas', function () {
    $browser = new PeramburUji($this)->masuk($this->user);
    $this->user->saveAppAuthenticationSecret(null);

    $browser->buka("/berkas/{$this->uuid}")->assertRedirect(PeramburUji::PEMASANGAN);
    expect(DB::table('access_logs')->count())->toBe(0);
});

test('akun yang ditutup langsung kehilangan akses berkas', function (string $akhiran) {
    $browser = new PeramburUji($this)->masuk($this->user);
    $browser->buka("/berkas/{$this->uuid}{$akhiran}")->assertOk();
    app(SwitchAccount::class)->handle($this->user, open: false);

    $browser->buka("/berkas/{$this->uuid}{$akhiran}")->assertForbidden();
    expect(DB::table('access_logs')->count())->toBe(1);
})->with('alamat login berkas');

test('tamu tetap ditolak, bukan diarahkan', function (string $akhiran) {
    new PeramburUji($this)->buka("/berkas/{$this->uuid}{$akhiran}")->assertForbidden();

    expect(DB::table('access_logs')->count())->toBe(0);
})->with('alamat login berkas');

test('sesi di browser lain terputus dari berkas setelah password diganti', function (string $akhiran) {
    $browser = new PeramburUji($this)->masuk($this->user);
    // Belum pernah membuka halaman apa pun sesudah login.
    $lain = new PeramburUji($this, '198.51.100.7')->masuk($this->user, langkah: 1);

    $browser->buka('/admin/profile')->assertOk();
    $browser->panggil(EditProfile::class, 'save', [
        'data.password' => 'password-baru', 'data.passwordConfirmation' => 'password-baru', 'data.currentPassword' => 'password',
    ])->assertOk();

    $lain->buka("/berkas/{$this->uuid}{$akhiran}")->assertRedirect('/admin/login');
    // Sesinya benar-benar habis, bukan hanya ditolak sekali.
    $lain->buka("/berkas/{$this->uuid}{$akhiran}")->assertForbidden();
    expect(DB::table('access_logs')->count())->toBe(0);

    $browser->buka("/berkas/{$this->uuid}{$akhiran}")->assertOk();
})->with('alamat login berkas');
