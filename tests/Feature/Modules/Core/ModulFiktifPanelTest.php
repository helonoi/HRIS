<?php

// Semua pengguna dan data di sini karangan.

use App\Filament\Auth\Login;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Modules\Core\Modules\DuplicatePanelAddress;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Resources\Resource;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Modules\Core\AlatUjiPanelModul;
use Tests\Feature\Modules\Core\MemakaiModulFiktif;
use Tests\Feature\PeramburUji;
use Tests\Fixtures\ModulFiktif\Contoh\Filament\Pages\HalamanContoh;
use Tests\Fixtures\ModulFiktif\Contoh\Filament\Resources\Contoh\ContohResource;
use Tests\Fixtures\ModulFiktif\Contoh\Filament\Resources\Contoh\Pages\ListContoh;
use Tests\Fixtures\ModulFiktif\Contoh\Filament\Widgets\JumlahContoh;
use Tests\Fixtures\ModulFiktif\Contoh\Models\Contoh;
use Tests\Fixtures\ModulFiktif\Penerima\Filament\Pages\HalamanPenerima;

uses(MemakaiModulFiktif::class);

const ALAMAT_MODUL_FIKTIF = ['/admin/contoh', '/admin/halaman-contoh', '/admin/halaman-penerima'];

beforeEach(function () {
    Schema::create('uji_modul_contoh', function (Blueprint $table) {
        $table->id();
        $table->string('nama');
    });
    Contoh::create(['nama' => 'Baris contoh karangan']);
});

it('menampilkan resource, halaman, dan widget modul fiktif di panel admin', function () {
    $browser = new PeramburUji($this)->masuk(User::factory()->withRole()->withAppAuthentication()->create());

    $browser->buka('/admin')->assertOk()->assertSeeText([
        'Daftar contoh fiktif', 'Halaman contoh fiktif', 'Halaman penerima fiktif', 'Jumlah contoh fiktif',
    ]);
    $browser->buka('/admin/contoh')->assertOk()->assertSeeText('Baris contoh karangan');
    $browser->buka('/admin/halaman-contoh')->assertOk();
    $browser->buka('/admin/halaman-penerima')->assertOk();
});

it('tidak menambahkan isi modul ke panel selain admin', function () {
    $panel = Panel::make()->id('uji');

    expect([...$panel->getResources(), ...$panel->getPages(), ...$panel->getWidgets()])->toBe([]);
});

it('mengarahkan tamu dan pengguna tanpa login dua langkah keluar dari halaman modul', function () {
    $tamu = new PeramburUji($this);
    $tanpaDuaLangkah = new PeramburUji($this);
    $tanpaDuaLangkah->isiPassword(User::factory()->withRole()->create()->email);

    foreach (ALAMAT_MODUL_FIKTIF as $alamat) {
        $tamu->buka($alamat)->assertRedirect('/admin/login');
        $tanpaDuaLangkah->buka($alamat)->assertRedirect(PeramburUji::PEMASANGAN);
    }

    expect(AlatUjiPanelModul::wajibLoginDuaLangkah())
        ->toMatchArray(['admin/contoh' => true, 'admin/halaman-contoh' => true, 'admin/halaman-penerima' => true]);
});

it('menutup komponen modul yang sudah terbuka bila login dua langkahnya dicabut', function () {
    $user = User::factory()->withRole()->withAppAuthentication()->create();
    $browser = new PeramburUji($this)->masuk($user);
    $terbuka = [];

    foreach (['/admin' => JumlahContoh::class, '/admin/contoh' => ListContoh::class, '/admin/halaman-contoh' => HalamanContoh::class] as $alamat => $class) {
        $browser->buka($alamat);
        $terbuka[$class] = $browser->snapshot[$class];
    }

    $browser->snapshot = $terbuka;
    foreach (array_keys($terbuka) as $class) {
        $browser->panggil($class, '$refresh')->assertOk();
    }

    $user->saveAppAuthenticationSecret(null);
    foreach (array_keys($terbuka) as $class) {
        $browser->panggil($class, '$refresh')->assertRedirect(PeramburUji::PEMASANGAN);
    }
});

it('tidak pernah menampilkan data resource tanpa policy', function () {
    $browser = new PeramburUji($this)->masuk(User::factory()->withRole()->withAppAuthentication()->create());
    expect(AlatUjiPanelModul::resourceTanpaPolicy())->toBe([]);

    // Seperti di server. Dengan mode debug, halaman galatnya menampilkan potongan kode tes ini, termasuk teks yang dicari.
    config(['app.debug' => false]);
    // Sama dengan policy yang belum dibuat: Laravel mencarinya, dan tidak menemukan apa pun.
    Gate::guessPolicyNamesUsing(fn () => []);
    $respons = $browser->buka('/admin/contoh')->assertInternalServerError()->assertDontSee('Baris contoh karangan');

    expect($respons->exception)->toBeInstanceOf(LogicException::class)
        ->and($respons->exception->getMessage())->toContain('Strict authorization mode is enabled', Contoh::class)
        ->and(AlatUjiPanelModul::resourceTanpaPolicy())->toBe([ContohResource::class, RoleResource::class, UserResource::class]);
    // Seluruh panel ikut mati, jadi resource seperti ini harus tertangkap sebelum digabung.
    $browser->buka('/admin')->assertInternalServerError();
});

it('punya isi panel yang sama dengan isi folder modul', function () {
    $folder = base_path('tests/Fixtures/ModulFiktif');

    expect(AlatUjiPanelModul::isiPanel('Tests\Fixtures\ModulFiktif'))
        ->toEqualCanonicalizing([ContohResource::class, HalamanContoh::class, HalamanPenerima::class, JumlahContoh::class])
        ->toEqualCanonicalizing(AlatUjiPanelModul::isiFolder($folder, 'Tests\Fixtures\ModulFiktif'));
});

final class ResourceGandaUji extends Resource
{
    protected static ?string $model = Contoh::class;

    protected static ?string $slug = 'contoh';

    public static function getPages(): array
    {
        return ['index' => ListContoh::route('/')];
    }
}

final class HalamanGandaUji extends Page
{
    protected static ?string $slug = 'contoh';
}

final class HalamanGandaHalamanUji extends Page
{
    protected static ?string $slug = 'halaman-contoh';
}

final class HalamanGandaLoginUji extends Page
{
    protected static ?string $slug = 'login';
}

final class DasborGandaUji extends Dashboard {}

it('menolak dua class di satu alamat', function (string $class, string $alamat, string $pertama, string $kedua) {
    $panel = Filament::getPanel('admin');
    is_subclass_of($class, Resource::class) ? $panel->resources([$class]) : $panel->pages([$class]);
    // Pendaftaran route panel diulang dari kosong, seperti saat aplikasi menyala.
    Route::setRoutes(new RouteCollection);

    expect(fn () => require base_path('vendor/filament/filament/routes/web.php'))
        ->toThrow(new DuplicatePanelAddress($alamat, $pertama, $kedua));
})->with([
    'resource dan resource' => [ResourceGandaUji::class, 'admin/contoh', ContohResource::class, ResourceGandaUji::class],
    'halaman dan resource' => [HalamanGandaUji::class, 'admin/contoh', HalamanGandaUji::class, ContohResource::class],
    'halaman dan halaman' => [HalamanGandaHalamanUji::class, 'admin/halaman-contoh', HalamanContoh::class, HalamanGandaHalamanUji::class],
    'dasbor' => [DasborGandaUji::class, 'admin', Dashboard::class, DasborGandaUji::class],
    // Tanpa ditolak, halaman ini menggantikan halaman login dan tidak ada yang bisa masuk.
    'halaman login' => [HalamanGandaLoginUji::class, 'admin/login', Login::class, HalamanGandaLoginUji::class],
]);
