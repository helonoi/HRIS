<?php

declare(strict_types=1);

namespace App\Filament\Resources\Roles;

use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;

/** Isian izin di halaman peran: satu daftar centang per model, di `data.izin.<Model>`. */
final class PermissionFields
{
    /** @return list<CheckboxList> */
    public static function components(): array
    {
        $labels = $fields = [];

        foreach (Filament::getResources() as $resource) {
            $labels[class_basename($resource::getModel())] = $resource::getNavigationLabel();
        }

        foreach (self::registered() as $model => $permissions) {
            $fields[] = CheckboxList::make("izin.{$model}")
                ->label($labels[$model] ?? $model)
                ->validationAttribute('izin')
                ->options(array_combine($permissions, array_map(self::actionLabel(...), $permissions)))
                ->columns(3);
        }

        return $fields;
    }

    /**
     * @param  list<string>  $permissions
     * @return array<string, list<string>>
     */
    public static function group(array $permissions): array
    {
        $groups = [];

        foreach ($permissions as $name) {
            $groups[Str::afterLast($name, ':')][] = $name;
        }

        return $groups;
    }

    /**
     * Diambil dari isian mentah. Filament membuang kunci yang tidak ada di formulir tanpa galat, padahal izin
     * karangan harus ditolak.
     *
     * @return list<string>
     *
     * @throws ValidationException
     */
    public static function selected(mixed $submitted): array
    {
        $submitted = Arr::wrap($submitted);

        if (array_diff_key($submitted, self::registered()) !== []) {
            throw ValidationException::withMessages(['data.izin' => __('validation.in', ['attribute' => 'izin'])]);
        }

        return array_values(Arr::flatten($submitted));
    }

    /**
     * Dari tabel, bukan dari daftar halaman, supaya izin yang halamannya sudah tidak ada tetap bisa dicabut.
     *
     * @return array<string, list<string>>
     */
    private static function registered(): array
    {
        return self::group(Permission::query()->orderBy('id')->pluck('name')->all());
    }

    private static function actionLabel(string $permission): string
    {
        $action = Str::beforeLast($permission, ':');

        return Lang::has("izin.{$action}") ? __("izin.{$action}") : Str::headline($action);
    }
}
