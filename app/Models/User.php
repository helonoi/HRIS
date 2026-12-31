<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Modules\Core\Contracts\AuditsCredentials;
use App\Modules\Core\Enums\AuditEvent;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements Auditable, FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery
{
    use AuditsCredentials {
        auditEventsFor as private credentialEventsFor;
    }

    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    // Kedua trait mengenkripsi kolomnya dengan APP_KEY, bukan PII_KEY, dan menambahkannya ke $hidden.
    use InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery;

    /**
     * Tanpa nama dan email, supaya tidak ada yang perlu dihapus dari riwayat atas permintaan pemiliknya. Isinya
     * bukan kolom: `peran` dicatat ChangeUserRoles, `berlaku_mulai` dicatat DatabaseUserAccounts, serta `alasan` dan
     * `pelaku_diakui` dicatat ResetAppAuthentication.
     *
     * @var list<string>
     */
    protected array $auditInclude = ['peran', 'berlaku_mulai', 'alasan', 'pelaku_diakui'];

    /** @var list<string> Dicatat auditEventsFor() sebagai kejadian, kecuali `remember_token` yang berganti di setiap logout. */
    protected array $auditExclude = ['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes', 'closed_at'];

    /**
     * Cukup punya satu peran, apa pun perannya, karena semua peran sekarang untuk panel ini. Sebelum ada peran untuk
     * aplikasi HP, ganti dengan izin khusus. Dibaca dari database, supaya peran yang dicabut langsung menutup panel.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->roles()->exists();
    }

    /**
     * Pencarian memakai where('email', ...) harus melewati ini juga. Hanya huruf ASCII yang dikecilkan, karena
     * mb_strtolower() mengubah huruf seperti U+212A menjadi `k` biasa, yaitu alamat milik orang lain.
     */
    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /** @return Attribute<string, string> */
    protected function email(): Attribute
    {
        return Attribute::set(fn (?string $email): ?string => $email === null ? null : self::normalizeEmail($email));
    }

    /**
     * Penutupan akun dikenali dari kolomnya, jadi tercatat dari jalur mana pun yang menyimpan model.
     *
     * @param  list<string>  $written
     * @return list<AuditEvent>
     */
    protected function auditEventsFor(string $event, array $written): array
    {
        $events = $this->credentialEventsFor($event, $written);

        // Pengguna baru yang terbuka tidak perlu dicatat dua kali.
        if (in_array('closed_at', $written, true) && ! ($event === 'created' && $this->closed_at === null)) {
            $events[] = $this->closed_at === null ? AuditEvent::AccountOpened : AuditEvent::AccountClosed;
        }

        return $events;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'closed_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
