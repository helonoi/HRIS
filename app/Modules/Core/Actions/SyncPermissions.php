<?php

declare(strict_types=1);

namespace App\Modules\Core\Actions;

use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;
use ReflectionClass;
use ReflectionMethod;
use Spatie\Permission\Guard;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Membuat izin `Aksi:Model` untuk semua resource, tanpa memberikannya ke peran mana pun. Internal modul Core. */
final readonly class SyncPermissions
{
    public function __construct(private PermissionRegistrar $registrar) {}

    /**
     * @return list<string> Izin yang baru dibuat.
     *
     * @throws LogicException Dua model bernama sama, atau model tanpa policy. Belum ada yang dibuat.
     */
    public function handle(): array
    {
        // Izin kedua nama ini sudah dipegang system admin, jadi model lain bernama sama akan ikut terbuka baginya.
        $models = ['Role' => Role::class, 'User' => User::class];
        $permissions = [];

        foreach (Filament::getPanels() as $panel) {
            foreach ($panel->getResources() as $resource) {
                $model = $resource::getModel();
                $name = class_basename($model);
                $models[$name] ??= $model;

                if ($models[$name] !== $model) {
                    throw new LogicException("Nama model {$name} dipakai {$models[$name]} dan {$model}, sehingga izinnya bertabrakan. Ganti nama salah satunya.");
                }

                $policy = Gate::getPolicyFor($model) ?? throw new LogicException("Model {$model} di {$resource} belum punya policy.");

                foreach (new ReflectionClass($policy)->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                    if ($this->isAction($method)) {
                        $permissions[] = ucfirst($method->name).":{$name}";
                    }
                }
            }
        }

        return DB::transaction(function () use ($permissions): array {
            DB::afterCommit(fn () => $this->registrar->forgetCachedPermissions());
            $guard = Guard::getDefaultName(User::class);

            return array_values(array_filter($permissions, fn (string $name): bool => Permission::query()
                ->firstOrCreate(['name' => $name, 'guard_name' => $guard])->wasRecentlyCreated));
        });
    }

    /** Method tanpa parameter tidak menerima pengguna, jadi tidak mungkin memeriksa izin. */
    private function isAction(ReflectionMethod $method): bool
    {
        return $method->getNumberOfParameters() > 0 && ! $method->isStatic() && ! str_starts_with($method->name, '__')
            && ! in_array($method->name, ['before', 'after'], true) && ! method_exists(HandlesAuthorization::class, $method->name);
    }
}
