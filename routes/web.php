<?php

use App\Modules\Core\Files\FileController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

// Tanpa middleware `auth`: FileVault yang menolak tamu. Halaman login milik panel, dan route bernama `login` tidak ada.
Route::get('/berkas/{uuid}', [FileController::class, 'show'])->name('berkas.lihat');
Route::get('/berkas/{uuid}/unduh', [FileController::class, 'download'])->name('berkas.unduh');
