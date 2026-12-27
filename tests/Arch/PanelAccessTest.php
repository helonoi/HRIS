<?php

use App\Filament\Auth\EditProfile;
use Filament\Auth\Pages\Login;
use Filament\Pages\Concerns\CanAuthorizeAccess;
use Filament\Pages\Dashboard;
use Filament\Pages\Page;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\Widget;
use Tests\Arch\Support\PanelAccess;

// Aturan dan batasnya ada di PanelAccess. Tepat tidaknya izin dibuktikan tes 403 tiap modul.

test('halaman dan widget Filament membatasi aksesnya', function () {
    // Satu per satu beserta alasannya. Tidak ada pengecualian per folder.
    $exceptions = [
        // Halaman profil: setiap pengguna panel harus bisa mengganti kata sandinya, dan hanya akunnya sendiri.
        EditProfile::class,
    ];

    expect(PanelAccess::report(PanelAccess::classesIn('app'), $exceptions))->toBe([]);
});

test('pengecualian hanya berlaku selama class-nya masih melanggar', function () {
    expect(PanelAccess::report([ContohHalamanPolos::class], [ContohHalamanPolos::class]))->toBe([])
        ->and(PanelAccess::report([ContohDibatasi::class], [ContohDibatasi::class])[0])->toContain('hapus dari daftar')
        ->and(PanelAccess::report([], ['App\Filament\SudahDihapus'])[0])->toContain('SudahDihapus');
});

test('halaman atau widget tanpa pembatasan akses ditolak dengan nama class-nya', function (string $class) {
    expect(PanelAccess::violations([$class]))->toHaveKey($class)
        ->and(PanelAccess::violations([$class])[$class])->toContain($class);
})->with([
    'halaman tanpa canAccess' => [ContohHalamanPolos::class],
    'widget tanpa canView' => [ContohWidgetPolos::class],
    'turunan Dashboard Filament' => [ContohDasbor::class],
    'turunan widget paket yang membatasi' => [ContohWidgetAkun::class],
    'canAccess dari trait paket' => [ContohTraitPaket::class],
    'return true' => [ContohReturnTrue::class],
    'return ! false' => [ContohBukanFalse::class],
    'perbandingan tetap' => [ContohPerbandingan::class],
    'arrow' => [ContohArrow::class],
    'badan kosong berkomentar' => [ContohKosong::class],
    'hanya memanggil induk Filament' => [ContohPanggilInduk::class],
    'memanggil induk paket yang membatasi' => [ContohPanggilIndukAkun::class],
    'menyebut nama class induk' => [ContohPanggilNama::class],
    'induk dan true' => [ContohIndukDanTrue::class],
    'memanggil induk kita yang tidak membatasi' => [ContohCucuTerbuka::class],
    'mewarisi return true dari induk kita' => [ContohAnakTerbuka::class],
    'return true lalu kode mati, dari trait kita' => [ContohPakaiTraitTerbuka::class],
    'turunan class abstrak' => [ContohAnakAbstrak::class],
    'class tidak bisa dimuat' => ['App\Filament\TidakAda'],
]);

test('halaman atau widget yang membatasi akses, atau di luar cakupan, diterima', function (string $class) {
    expect(PanelAccess::violations([$class]))->toBe([]);
})->with([
    'halaman dengan canAccess' => [ContohDibatasi::class],
    'widget dengan canView' => [ContohWidgetDibatasi::class],
    'menutup untuk semua' => [ContohDitutup::class],
    'mewarisi dari induk kita' => [ContohAnakDibatasi::class],
    'memanggil induk kita yang membatasi' => [ContohCucuDibatasi::class],
    'canAccess dari trait kita' => [ContohPakaiTrait::class],
    'induk dan pemeriksaan lain' => [ContohIndukDanPeriksa::class],
    'beberapa pernyataan' => [ContohBertahap::class],
    'class abstrak' => [ContohAbstrak::class],
    'halaman resource' => [ContohHalamanResource::class],
    'SimplePage seperti Login' => [ContohLogin::class],
]);

class ContohHalamanPolos extends Page {}
class ContohWidgetPolos extends Widget {}
class ContohDasbor extends Dashboard {}
class ContohWidgetAkun extends AccountWidget {}
class ContohHalamanResource extends ResourcePage {}
class ContohLogin extends Login {}

class ContohTraitPaket extends Page
{
    use CanAuthorizeAccess;
}

class ContohReturnTrue extends Page
{
    public static function canAccess(): bool
    {
        return true;
    }
}

class ContohBukanFalse extends Page
{
    public static function canAccess(): bool
    {
        return ! false;
    }
}

class ContohPerbandingan extends Page
{
    public static function canAccess(): bool
    {
        return 1 === 1 || auth()->check();
    }
}

class ContohArrow extends Page
{
    public static function canAccess(): bool
    {
        return (fn (): bool => true)();
    }
}

class ContohKosong extends Page
{
    public static function canAccess(): bool
    {
        // Semua boleh.
    }
}

class ContohPanggilInduk extends Page
{
    public static function canAccess(): bool
    {
        return parent::canAccess();
    }
}

class ContohPanggilIndukAkun extends AccountWidget
{
    public static function canView(): bool
    {
        return parent::canView();
    }
}

class ContohPanggilNama extends Widget
{
    public static function canView(): bool
    {
        return Widget::canView();
    }
}

class ContohIndukDanTrue extends Page
{
    public static function canAccess(): bool
    {
        return parent::canAccess() && true;
    }
}

class ContohDibatasi extends Page
{
    public static function canAccess(): bool
    {
        return auth()->check();
    }
}

class ContohWidgetDibatasi extends Widget
{
    public static function canView(): bool
    {
        return auth()->check();
    }
}

class ContohDitutup extends Page
{
    public static function canAccess(): bool
    {
        return false;
    }
}

class ContohBertahap extends Page
{
    public static function canAccess(): bool
    {
        abort_unless(auth()->check(), 403);

        return true;
    }
}

class ContohAnakTerbuka extends ContohReturnTrue {}
class ContohAnakDibatasi extends ContohDibatasi {}

class ContohCucuTerbuka extends ContohReturnTrue
{
    public static function canAccess(): bool
    {
        return parent::canAccess();
    }
}

class ContohCucuDibatasi extends ContohDibatasi
{
    public static function canAccess(): bool
    {
        return parent::canAccess();
    }
}

class ContohIndukDanPeriksa extends Page
{
    public static function canAccess(): bool
    {
        return parent::canAccess() && auth()->check();
    }
}

trait ContohTraitDibatasi
{
    public static function canAccess(): bool
    {
        return auth()->check();
    }
}

trait ContohTraitTerbuka
{
    public static function canAccess(): bool
    {
        return true;

        abort(403);
    }
}

class ContohPakaiTrait extends Page
{
    use ContohTraitDibatasi;
}

class ContohPakaiTraitTerbuka extends Page
{
    use ContohTraitTerbuka;
}

abstract class ContohAbstrak extends Page {}
class ContohAnakAbstrak extends ContohAbstrak {}
