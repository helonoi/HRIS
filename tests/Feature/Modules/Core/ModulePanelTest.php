<?php

use Tests\Feature\Modules\Core\AlatUjiPanelModul;

// Isi app/Modules/ yang sesungguhnya. ModulFiktifPanelTest membuktikan alatnya menemukan yang salah.

it('menampilkan semua resource, halaman, dan widget modul di panel admin', function () {
    expect(AlatUjiPanelModul::isiPanel('App\Modules'))
        ->toEqualCanonicalizing(AlatUjiPanelModul::isiFolder(app_path('Modules'), 'App\Modules'));
});

it('hanya berisi resource yang punya policy', function () {
    expect(AlatUjiPanelModul::resourceTanpaPolicy())->toBe([]);
});

it('mewajibkan login dua langkah di semua halaman panel', function () {
    $alamat = AlatUjiPanelModul::wajibLoginDuaLangkah();

    expect($alamat)->toHaveKeys(['admin', 'admin/profile'])
        ->and(array_keys($alamat, false, true))->toBe([]);
});
