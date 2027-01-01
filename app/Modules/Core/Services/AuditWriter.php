<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Modules\Core\Contracts\AuditsSafely;
use App\Modules\Core\Exceptions\AuditFailed;
use App\Modules\Core\Listeners\TrackArtisanCommand;
use App\Modules\Core\Listeners\TrackLivewirePage;
use App\Modules\Core\Models\Audit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use LogicException;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Contracts\AuditDriver;

/**
 * Satu-satunya penulis tabel `audits`. Internal modul Core; modul lain memakai AuditsSafely.
 *
 * Dari toAudit() hanya diambil nilai lama dan baru, lalu disamarkan sekali lagi. Kolom lain diisi di
 * sini, jadi tag, resolver, atau transformAudit() buatan model tidak bisa menambah apa pun.
 */
final class AuditWriter implements AuditDriver
{
    public function audit(Auditable $model): ?Audit
    {
        if (! $model instanceof Model || ! in_array(AuditsSafely::class, class_uses_recursive($model), true)) {
            throw new LogicException($model::class.' harus memakai trait '.AuditsSafely::class.', bukan trait audit bawaan paket.');
        }

        $event = (string) $model->getAuditEvent();

        // Isinya tidak diulang di pesan, karena bisa saja berisi NIK.
        if (! AuditMask::isName($event)) {
            throw new InvalidArgumentException('Nama kejadian audit hanya boleh berisi huruf, angka, dan garis bawah.');
        }

        $data = $model->toAudit();
        $old = AuditMask::values($model, $data['old_values'] ?? []);
        $new = AuditMask::values($model, $data['new_values'] ?? []);

        // Hanya kolom yang dikecualikan yang berubah, misalnya updated_at.
        if ($event === 'updated' && $old === [] && $new === []) {
            return null;
        }

        $user = Auth::user();
        $record = [
            'user_type' => $user instanceof Model ? $user->getMorphClass() : null,
            'user_id' => $user?->getAuthIdentifier(),
            'event' => $event,
            'auditable_type' => $model->getMorphClass(),
            'auditable_id' => $this->storedKey($model),
            'old_values' => $this->encode($old),
            'new_values' => $this->encode($new),
            // Console dan queue worker juga punya objek Request buatan. Hanya request HTTP sungguhan yang punya route.
            'ip_address' => request()->route() === null ? null : request()->ip(),
            'context' => $this->context(),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        try {
            // Lewat koneksi model, supaya selalu satu transaksi dengan perubahan datanya.
            $id = $model->getConnection()->table((new Audit)->getTable())->insertGetId($record);
        } catch (QueryException $exception) {
            throw new AuditFailed((string) $exception->getCode());
        }

        return (new Audit)->newFromBuilder(['id' => $id, ...$record]);
    }

    /** Paket memanggil ini untuk membuang catatan lama. Catatan audit tidak pernah dihapus dari sini. */
    public function prune(Auditable $model): bool
    {
        return false;
    }

    /** Id seperti yang tersimpan di database, bukan yang baru diisi pemanggil. */
    private function storedKey(Model $model): int
    {
        $name = $model->getKeyName();
        $key = $model->getRawOriginal($name) ?? $model->getAttributes()[$name] ?? null;

        if (! is_int($key)) {
            throw new LogicException($model::class.' harus tersimpan dan ber-id bilangan bulat supaya bisa diaudit.');
        }

        return $key;
    }

    /**
     * Pola route seperti di file route, misalnya `berkas/{uuid}`, atau nama perintah artisan. Keduanya ditulis
     * di kode, jadi tidak ada yang berasal dari alamat, header, atau argumen. Null bila tidak ada keduanya.
     * Pembaruan Livewire tercatat dengan pola halaman asalnya, atau `livewire/update` bila tidak diketahui.
     */
    private function context(): ?string
    {
        $route = request()->route();

        if (! $route instanceof Route) {
            return app(TrackArtisanCommand::class)->current();
        }

        // Alamat Livewire memuat potongan turunan APP_KEY, misalnya `livewire-1a2b3c4d/update`.
        return preg_replace('~^livewire-[0-9a-f]+/~', 'livewire/', TrackLivewirePage::current() ?? $route->uri());
    }

    /** @param  array<string, scalar|null>  $values */
    private function encode(array $values): string
    {
        return json_encode((object) $values, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
