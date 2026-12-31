<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Models\User;
use App\Modules\Core\Actions\ChangeUserRoles;
use App\Modules\Core\Actions\SwitchAccount;
use App\Modules\Core\Contracts\UserAccounts;
use App\Modules\Core\Enums\AuditEvent;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/** Internal modul Core; pemanggil memakai UserAccounts. */
final readonly class DatabaseUserAccounts implements UserAccounts
{
    public function __construct(private SwitchAccount $switchAccount, private ChangeUserRoles $changeUserRoles) {}

    public function close(int $userId): void
    {
        $this->switchAccount->handle(User::query()->findOrFail($userId), open: false);
    }

    public function revokeRoles(int $userId): bool
    {
        return DB::transaction(function () use ($userId): bool {
            // Dikunci sebelum perannya dibaca, supaya peran yang baru saja diberikan orang lain ikut tercabut.
            $user = User::query()->lock('for no key update')->findOrFail($userId);
            $roles = array_values(Role::query()->whereKey($user->roles()->allRelatedIds())->get()->all());

            if ($roles === []) {
                return false;
            }

            $this->changeUserRoles->handle($user, revoke: $roles);

            return true;
        });
    }

    public function recordEmployeeAccess(int $userId, bool $open, DateTimeInterface $effectiveFrom): void
    {
        User::query()->findOrFail($userId)->recordAuditEvent(
            ($open ? AuditEvent::EmployeeAccessOpened : AuditEvent::EmployeeAccessClosed)->value,
            new: ['berlaku_mulai' => $effectiveFrom->format('Y-m-d')],
        );
    }
}
