<?php

use App\Http\Middleware\RequireMultiFactorUnlessGuest;
use App\Modules\Core\Files\FileController;
use Filament\Http\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

// Tanpa middleware `auth`: FileVault yang menolak tamu. Halaman login milik panel, dan route bernama `login` tidak ada.
// Seperti di panel, sesi lama terputus setelah password diganti, dan login dua langkah wajib terpasang.
Route::middleware([AuthenticateSession::class, RequireMultiFactorUnlessGuest::class])->group(function (): void {
    Route::get('/berkas/{uuid}', [FileController::class, 'show'])->name('berkas.lihat');
    Route::get('/berkas/{uuid}/unduh', [FileController::class, 'download'])->name('berkas.unduh');
});
