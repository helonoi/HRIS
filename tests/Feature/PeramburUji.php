<?php

namespace Tests\Feature;

use App\Filament\Auth\Login;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Satu browser fiktif: menyimpan cookie, dan mengirim permintaan Livewire ke alamat yang sama dengan browser asli.
 * `Livewire::test()` tidak dipakai karena melewati middleware, padahal di sana kewajiban login dua langkah dijaga.
 */
final class PeramburUji
{
    public const string PEMASANGAN = '/admin/multi-factor-authentication/set-up';

    /** @var array<string, string> */
    public array $cookie = [];

    /** @var array<string, string> snapshot Livewire di halaman terakhir, menurut nama komponennya */
    public array $snapshot = [];

    public function __construct(private readonly TestCase $tes, private readonly string $ip = '203.0.113.9')
    {
        // Jawaban login sengaja ditahan setengah detik. Yang menguji lamanya mematikan ini lagi.
        Sleep::fake();
    }

    /** Kode aplikasi authenticator. Uji yang mengharapkan kode diterima memakai langkah 0 atau 1, supaya tidak gagal bila waktunya berganti di tengah tes. */
    public static function kode(User|string $rahasia, int $langkah = 0): string
    {
        $mesin = app(Google2FA::class);

        return $mesin->oathTotp($rahasia instanceof User ? $rahasia->getAppAuthenticationSecret() : $rahasia, $mesin->getTimestamp() + $langkah);
    }

    public function buka(string $alamat): TestResponse
    {
        $respons = $this->kirim('GET', $alamat);
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $respons->getContent(), $temuan);
        $this->snapshot = [];

        foreach ($temuan[1] as $teks) {
            $teks = html_entity_decode($teks, ENT_QUOTES);
            $this->snapshot[json_decode($teks, true)['memo']['name']] = $teks;
        }

        return $respons;
    }

    /**
     * @param  array<string, mixed>  $isian
     * @param  list<mixed>  $parameter
     */
    public function panggil(string $komponen, string $method, array $isian = [], array $parameter = []): TestResponse
    {
        $respons = $this->kirim('POST', Livewire::getUpdateUri(), (string) json_encode(['components' => [[
            'snapshot' => $this->snapshot[$komponen],
            'updates' => (object) $isian,
            'calls' => [['path' => '', 'method' => $method, 'params' => $parameter]],
        ]]]));

        if ($respons->isOk()) {
            $this->snapshot[$komponen] = $respons->json('components.0.snapshot');
        }

        return $respons;
    }

    /** Membuka jendela tombol di bagian login dua langkah, lalu mengirim isinya. */
    public function jalankanTombol(string $komponen, string $tombol, array $isian): TestResponse
    {
        $this->panggil($komponen, 'mountAction', [], [$tombol, [], ['schemaComponent' => 'content.app']]);

        return $this->panggil($komponen, 'callMountedAction', $this->isianTombol($isian));
    }

    public function isianTombol(array $isian): array
    {
        return array_combine(array_map(fn (string $nama) => "mountedActions.0.data.{$nama}", array_keys($isian)), $isian);
    }

    public function isiPassword(string $email, string $password = 'password', array $lain = []): TestResponse
    {
        $this->buka('/admin/login')->assertOk();

        return $this->panggil(Login::class, 'authenticate', ['data.email' => $email, 'data.password' => $password, ...$lain]);
    }

    public function isiKode(string $kode): TestResponse
    {
        return $this->panggil(Login::class, 'authenticate', ['data.multiFactor.app.code' => $kode]);
    }

    public function isiKodePemulihan(string $kode): TestResponse
    {
        $this->panggil(Login::class, '$refresh', ['data.multiFactor.app.useRecoveryCode' => true]);

        return $this->panggil(Login::class, 'authenticate', ['data.multiFactor.app.recoveryCode' => $kode]);
    }

    public function masuk(User $user, int $langkah = 0): self
    {
        $this->isiPassword($user->email);
        $this->isiKode(self::kode($user, $langkah))->assertJsonPath('components.0.effects.redirect', url('/admin'));

        return $this;
    }

    public function sudahMasuk(): bool
    {
        return $this->buka('/admin')->isOk();
    }

    /** @return array<string, list<string>> */
    public function galat(string $komponen): array
    {
        return json_decode($this->snapshot[$komponen], true)['memo']['errors'];
    }

    public function kirim(string $method, string $alamat, ?string $json = null): TestResponse
    {
        // Aplikasi tesnya sama untuk semua permintaan, jadi pengguna, sesi, dan pemeriksaan yang masih diingatnya dilupakan dulu.
        Auth::forgetGuards();
        Livewire::flushState();
        Session::driver()->flush();

        $respons = $this->tes->call($method, $alamat, [], $this->cookie, [], [
            'REMOTE_ADDR' => $this->ip,
            ...($json === null ? [] : ['CONTENT_TYPE' => 'application/json', 'HTTP_X_LIVEWIRE' => '1']),
        ], $json);

        foreach ($respons->headers->getCookies() as $cookie) {
            $this->cookie[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $respons;
    }
}
