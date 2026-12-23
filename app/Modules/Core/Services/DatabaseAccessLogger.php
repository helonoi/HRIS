<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Models\User;
use App\Modules\Core\Contracts\AccessLogger;
use App\Modules\Core\Enums\AccessAction;
use App\Modules\Core\Exceptions\AccessLogFailed;
use App\Modules\Core\Models\AccessLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use ReflectionClass;
use SensitiveParameter;

/** Menulis ke tabel `access_logs`. Internal modul Core; pemanggil memakai AccessLogger. */
final readonly class DatabaseAccessLogger implements AccessLogger
{
    private const int USER_AGENT_MAX_LENGTH = 1000;

    public function record(User $actor, AccessAction $action, #[SensitiveParameter] Model|string $subject): void
    {
        // Console dan queue worker juga punya objek Request, buatan SetRequestForConsole, dengan IP
        // 127.0.0.1. Hanya request HTTP sungguhan yang punya route.
        $request = request()->route() === null ? null : request();

        $record = [
            'user_id' => $this->storedKey($actor),
            'action' => $action->value,
            'subject_type' => $this->subjectType($subject),
            'subject_id' => is_string($subject) ? null : $this->storedKey($subject),
            'ip_address' => $request?->ip(),
            'user_agent' => $this->cleanUserAgent($request?->userAgent()),
            'created_at' => now(),
        ];

        try {
            // Bukan save(), yang diam-diam mengembalikan false bila sebuah event listener membatalkannya.
            AccessLog::query()->insert($record);
        } catch (QueryException $exception) {
            throw new AccessLogFailed((string) $exception->getCode());
        }
    }

    /** @return class-string<Model> */
    private function subjectType(#[SensitiveParameter] Model|string $subject): string
    {
        // Teksnya tidak diulang di pesan, karena bisa saja berisi NIK.
        if (! is_subclass_of($subject, Model::class)) {
            throw new InvalidArgumentException('Subjek catatan akses harus model atau nama class model.');
        }

        // Ejaan resmi, karena PHP menerima nama class dengan huruf besar-kecil yang berbeda.
        return (new ReflectionClass($subject))->getName();
    }

    /** Id seperti yang terakhir dibaca dari atau disimpan ke database, bukan yang diisi pemanggil. */
    private function storedKey(Model $model): int
    {
        // Nilai mentah, karena cast ke integer mengubah "12ab" menjadi 12.
        $key = $model->exists ? $model->getRawOriginal($model->getKeyName()) : null;

        if (! is_int($key)) {
            throw new InvalidArgumentException('Pelaku dan subjek catatan akses harus tersimpan dan ber-id bilangan bulat: '.$model::class);
        }

        return $key;
    }

    /** Header ini bebas diisi klien, jadi tidak boleh bisa membuat pencatatan ditolak PostgreSQL. */
    private function cleanUserAgent(?string $userAgent): ?string
    {
        return $userAgent === null
            ? null
            : mb_substr(str_replace("\0", '', mb_scrub($userAgent, 'UTF-8')), 0, self::USER_AGENT_MAX_LENGTH, 'UTF-8');
    }
}
