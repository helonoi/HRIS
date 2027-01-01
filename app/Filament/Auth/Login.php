<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Models\User;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;

/**
 * Tanpa pilihan "ingat saya", karena cookie-nya membuat sesi baru tanpa meminta kode login dua langkah. Filament hanya
 * membaca isian yang ada di formulir, jadi nilai yang dikirim paksa ikut diabaikan.
 */
final class Login extends BaseLogin
{
    /** Satu kantor bisa memakai satu IP publik. Tebakan password ditahan PasswordAttempts, yang menghitung per akun. */
    private const int ATTEMPTS_PER_IP = 30;

    /** Tempat yang dipesan di PasswordAttempts selama password diperiksa. */
    private ?string $ticket = null;

    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        // Sebelum formulirnya diperiksa, karena aturan `email` menolak spasi di tepinya. Isian yang bukan teks dikosongkan.
        $email = $this->data['email'] ?? null;
        $this->data['email'] = is_string($email) ? User::normalizeEmail($email) : null;

        try {
            return parent::authenticate();
        } finally {
            if ($this->ticket !== null) {
                app(PasswordAttempts::class)->release((string) $this->data['email'], $this->ticket);
            }
        }
    }

    /**
     * Dipanggil Filament sekali sebelum password diperiksa, tetapi tidak saat kode login dua langkah dikirim. Batas per
     * akun ikut diperiksa di sini, supaya jawabannya sama persis dengan batas per IP.
     *
     * @param  int  $maxAttempts  diganti ATTEMPTS_PER_IP
     * @param  int  $decaySeconds
     * @param  string|null  $method
     * @param  string|null  $component
     */
    protected function rateLimit($maxAttempts, $decaySeconds = 60, $method = null, $component = null): void
    {
        parent::rateLimit(self::ATTEMPTS_PER_IP, $decaySeconds, 'authenticate', $component);

        $ticket = bin2hex(random_bytes(16));
        $wait = app(PasswordAttempts::class)->reserve((string) $this->data['email'], $ticket);

        if ($wait > 0) {
            throw new TooManyRequestsException(self::class, 'authenticate', request()->ip(), $wait);
        }

        $this->ticket = $ticket;
    }

    /** Password salah, atau akunnya tidak boleh masuk panel: tempatnya tidak dikembalikan. */
    protected function throwFailureValidationException(): never
    {
        $this->ticket = null;

        parent::throwFailureValidationException();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
        ]);
    }
}
