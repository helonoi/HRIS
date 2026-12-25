<?php

use App\Modules\Core\Files\FileController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Tanpa middleware `auth`: FileVault yang menolak tamu, dan route `login` belum ada.
Route::get('/berkas/{uuid}', [FileController::class, 'show'])->name('berkas.lihat');
Route::get('/berkas/{uuid}/unduh', [FileController::class, 'download'])->name('berkas.unduh');
