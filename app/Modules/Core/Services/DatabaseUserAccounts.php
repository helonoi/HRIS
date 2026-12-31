<?php

declare(strict_types=1);

namespace App\Modules\Core\Services;

use App\Models\User;
use App\Modules\Core\Actions\SwitchAccount;
use App\Modules\Core\Contracts\UserAccounts;

/** Internal modul Core; pemanggil memakai UserAccounts. */
final readonly class DatabaseUserAccounts implements UserAccounts
{
    public function __construct(private SwitchAccount $switchAccount) {}

    public function close(int $userId): void
    {
        $this->switchAccount->handle(User::query()->findOrFail($userId), open: false);
    }
}
