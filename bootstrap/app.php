<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })
    ->booted(function (): void {
        // Diperiksa di sini, bukan di config/trustedproxy.php: exception dari file config terjadi
        // sebelum Laravel bisa menampilkannya, sehingga di HTTP pesannya tertutup galat lain.
        $rejected = config('trustedproxy.rejected_positions', []);

        if ($rejected !== []) {
            throw new RuntimeException(
                'TRUSTED_PROXIES ditolak di entri ke-'.implode(', ', $rejected).': bukan alamat IP atau CIDR yang sah, '
                .'atau berarti percaya siapa saja (misalnya * dan 0.0.0.0/0). Isi dengan alamat reverse proxy, '
                .'dipisah koma, atau kosongkan.'
            );
        }
    })->create();
