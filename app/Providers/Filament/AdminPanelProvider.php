<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Filament\InitialsAvatarProvider;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Users\UserResource;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

final class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->strictAuthorization()
            ->login(Login::class)
            ->profile(EditProfile::class)
            // Filament memasang kewajiban ini di setiap halaman dan resource. Route yang ditambahkan sendiri lewat
            // `authenticatedRoutes()` tidak ikut terjaga.
            ->multiFactorAuthentication(
                // Satu langkah waktu, 30 detik, sebelum dan sesudahnya. Bawaan Filament delapan (4 menit).
                AppAuthentication::make()->recoverable()->codeWindow(1),
                isRequired: true,
            )
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->pages([Dashboard::class])
            ->resources([RoleResource::class, UserResource::class])
            ->widgets([AccountWidget::class])
            // Susunan bawaan Filament. Jangan dikurangi.
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class]);
    }
}
