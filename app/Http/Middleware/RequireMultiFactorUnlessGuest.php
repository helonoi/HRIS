<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

/**
 * Kewajiban login dua langkah yang sama dengan panel, untuk route di luar panel. Tamu diteruskan, karena
 * penolakannya diurus route-nya sendiri.
 */
final class RequireMultiFactorUnlessGuest extends EnsureMultiFactorAuthenticationIsEnabled
{
    public function handle(Request $request, Closure $next): mixed
    {
        return Filament::auth()->guest() ? $next($request) : parent::handle($request, $next);
    }
}
