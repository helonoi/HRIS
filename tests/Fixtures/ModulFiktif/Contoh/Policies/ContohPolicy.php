<?php

namespace Tests\Fixtures\ModulFiktif\Contoh\Policies;

final class ContohPolicy
{
    public function viewAny(): bool
    {
        return true;
    }
}
