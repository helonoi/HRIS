<?php

// Semua pengguna, password, dan kode di sini karangan. Kode wilayah 99 tidak ada, jadi NIK-nya bukan milik siapa pun.

use App\Filament\Auth\EditProfile;
use App\Models\User;
use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication as SetUpPage;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Component;
use Livewire\EventBus;
use Livewire\Features\SupportFileUploads\GenerateSignedUploadUrl;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Feature\Modules\Core\ModelUjiAudit;
use Tests\Feature\PeramburUji;

const NIK_UJI_LIVEWIRE = '9971040404040004';

function catatUjiLivewire(string $kejadian): void
{
    (new ModelUjiAudit)->setRawAttributes(['id' => 7], true)->recordAuditEvent($kejadian);
}

/** @return list<array{string, string|null}> kejadian dan context-nya, sesudah memastikan tidak ada NIK yang tersimpan */
function konteksLivewire(): array
{
    expect((string) DB::scalar("select string_agg(audits::text, ' ') from audits"))->not->toContain(NIK_UJI_LIVEWIRE);

    return DB::table('audits')->orderBy('id')->get()->map(fn (object $baris): array => [$baris->event, $baris->context])->all();
}

class AnakUjiLivewire extends Component
{
    public function mount(): void
    {
        catatUjiLivewire('anak');
    }

    public function render(): string
    {
        return '<div></div>';
    }
}

class HalamanUjiLivewire extends Component
{
    public bool $beranak = false;

    public function hydrate(): void
    {
        catatUjiLivewire('hydrate');
    }

    public function catat(): void
    {
        catatUjiLivewire('aksi');
    }

    public function tanpaRoute(): void
    {
        Route::setRoutes(new RouteCollection);
        catatUjiLivewire('aksi');
    }

    public function memperbaruiLain(string $snapshot): void
    {
        Livewire::update(json_decode($snapshot, true), [], []);
        catatUjiLivewire('aksi');
    }

    public function render(): string
    {
        return $this->beranak ? '<div><livewire:anak-uji-livewire /></div>' : '<div></div>';
    }
}

beforeEach(function () {
    // Header ini ikut di setiap permintaan browser fiktif.
    $this->withServerVariables(['HTTP_REFERER' => 'http://localhost/'.NIK_UJI_LIVEWIRE.'?nik='.NIK_UJI_LIVEWIRE]);
    $this->browser = new PeramburUji($this);

    Livewire::component('anak-uji-livewire', AnakUjiLivewire::class);
    Livewire::component('halaman-uji-livewire', HalamanUjiLivewire::class);
    $halaman = fn (): string => Livewire::mount('halaman-uji-livewire');
    Route::get('uji-a/{record}/ubah', $halaman)->middleware('web');
    Route::get('uji-b/{lain?}', $halaman)->middleware('web');
    // Halaman galat 404 tidak punya route.
    app(ExceptionHandler::class)->renderable(fn (NotFoundHttpException $galat) => response($halaman()));
});

/** Isi satu komponen seperti yang dikirim browser dari halaman di alamat itu. */
function komponenUjiLivewire(string $awalan, string $method = 'catat', array $isian = []): array
{
    test()->browser->buka("/{$awalan}/".NIK_UJI_LIVEWIRE.($awalan === 'uji-a' ? '/ubah' : '').'?nik='.NIK_UJI_LIVEWIRE);

    return ['snapshot' => test()->browser->snapshot['halaman-uji-livewire'], 'updates' => (object) $isian,
        'calls' => [['path' => '', 'method' => $method, 'params' => []]]];
}

function kirimUjiLivewire(array ...$komponen): TestResponse
{
    return test()->browser->kirim('POST', Livewire::getUpdateUri().'?nik='.NIK_UJI_LIVEWIRE, (string) json_encode(['components' => $komponen]));
}

test('mengganti password di halaman profil mencatat pola halaman profil', function () {
    $this->browser->masuk(User::factory()->withRole()->withAppAuthentication()->createQuietly());
    $this->browser->buka('/admin/profile?nik='.NIK_UJI_LIVEWIRE)->assertOk();
    $this->browser->panggil(EditProfile::class, 'save', ['data.password' => 'password-baru',
        'data.passwordConfirmation' => 'password-baru', 'data.currentPassword' => 'password'])->assertOk();

    expect(konteksLivewire())->toBe([['password_diganti', 'admin/profile']]);
});

test('memasang login dua langkah mencatat pola halaman pemasangan', function () {
    $this->browser->isiPassword(User::factory()->withRole()->createQuietly()->email);
    $this->browser->buka(PeramburUji::PEMASANGAN.'?nik='.NIK_UJI_LIVEWIRE)->assertOk();
    $this->browser->panggil(SetUpPage::class, 'mountAction', [], ['setUpAppAuthentication', [], ['schemaComponent' => 'content.app']]);
    $tersandi = json_decode($this->browser->snapshot[SetUpPage::class], true)['data']['mountedActions'][0][0][0]['arguments'][0]['encrypted'];
    $this->browser->panggil(SetUpPage::class, 'callMountedAction',
        $this->browser->isianTombol(['code' => PeramburUji::kode(decrypt($tersandi)['secret']), 'password' => 'password']))->assertOk();

    expect(konteksLivewire())->toBe([
        ['login_dua_langkah_dipasang', 'admin/multi-factor-authentication/set-up'],
        ['kode_pemulihan_dibuat', 'admin/multi-factor-authentication/set-up'],
    ]);
});

test('memakai kode pemulihan mencatat pola halaman login', function () {
    $user = User::factory()->withRole()->withAppAuthentication()->createQuietly(['app_authentication_recovery_codes' => [Hash::make('pemulihan-fiktif')]]);
    $this->browser->isiPassword($user->email);
    $this->browser->isiKodePemulihan('pemulihan-fiktif')->assertOk();

    expect(konteksLivewire())->toBe([['kode_pemulihan_dipakai', 'admin/login']]);
});

test('setiap komponen tercatat dengan halamannya sendiri, dan tidak ada yang tertinggal', function () {
    $komponen = [komponenUjiLivewire('uji-a'), komponenUjiLivewire('tidak-ada'), komponenUjiLivewire('uji-b', isian: ['beranak' => true])];
    kirimUjiLivewire(...$komponen)->assertOk();
    kirimUjiLivewire(komponenUjiLivewire('uji-a', 'tidakAda'))->assertInternalServerError();

    Route::get('uji-biasa/{nik}', fn () => catatUjiLivewire('biasa'));
    $this->get('/uji-biasa/'.NIK_UJI_LIVEWIRE)->assertOk();

    expect(konteksLivewire())->toBe([
        ['hydrate', 'uji-a/{record}/ubah'], ['aksi', 'uji-a/{record}/ubah'],
        ['hydrate', 'livewire/update'], ['aksi', 'livewire/update'],
        ['hydrate', 'uji-b/{lain?}'], ['aksi', 'uji-b/{lain?}'], ['anak', 'uji-b/{lain?}'],
        ['hydrate', 'uji-a/{record}/ubah'],
        ['biasa', 'uji-biasa/{nik}'],
    ])
        // Proses yang hidup lama tidak menumpuk pengait dari setiap permintaan.
        ->and((fn (): int => count($this->listenersBefore['hydrate']))->call(app(EventBus::class)))->toBe(1);
});

test('komponen yang diperbarui di dalam komponen lain memakai halamannya sendiri', function () {
    $luar = komponenUjiLivewire('uji-a', 'memperbaruiLain');
    $luar['calls'][0]['params'] = [komponenUjiLivewire('uji-b')['snapshot']];
    kirimUjiLivewire($luar)->assertOk();

    expect(konteksLivewire())->toBe([['hydrate', 'uji-a/{record}/ubah'], ['hydrate', 'uji-b/{lain?}'], ['aksi', 'uji-a/{record}/ubah']]);
});

test('pola yang tidak terdaftar sebagai route tidak dicatat', function () {
    kirimUjiLivewire(komponenUjiLivewire('uji-a', 'tanpaRoute'));

    expect(konteksLivewire())->toBe([['hydrate', 'uji-a/{record}/ubah'], ['aksi', 'livewire/update']]);
});

test('snapshot yang diubah tangan ditolak tanpa meninggalkan catatan', function (string $kunci, string $isi) {
    $komponen = komponenUjiLivewire('uji-a');
    $snapshot = json_decode($komponen['snapshot'], true);
    data_set($snapshot, $kunci, $isi);
    // Dengan debug menyala, Laravel menampilkan halaman galat 500, bukan 419.
    config(['app.debug' => false]);

    kirimUjiLivewire(['snapshot' => (string) json_encode($snapshot)] + $komponen)->assertStatus(419);
    expect(konteksLivewire())->toBe([]);
})->with([['memo.route.uri', 'uji-b/{lain?}'], ['memo.route.uri', NIK_UJI_LIVEWIRE], ['memo.path', 'uji-b']]);

test('unggahan berkas tercatat tanpa bagian acak alamatnya', function () {
    Storage::fake('tmp-for-tests');
    Event::listen(RouteMatched::class, fn () => catatUjiLivewire('unggah'));
    $this->post(app(GenerateSignedUploadUrl::class)->forLocal(), ['files' => [UploadedFile::fake()->create('fiktif.txt', 1)]])->assertOk();

    expect(konteksLivewire())->toBe([['unggah', 'livewire/upload-file']]);
});

test('Livewire::test() tetap berjalan', function () {
    Livewire::test('halaman-uji-livewire')->call('catat')->assertOk();

    expect(array_column(konteksLivewire(), 0))->toBe(['hydrate', 'aksi']);
});
