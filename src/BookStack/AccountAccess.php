<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Access\LoginService;
use BookStack\Permissions\Permission;
use BookStack\Users\Models\User;

final readonly class AccountAccess
{
    public function __construct(private LoginService $loginService)
    {
    }

    public function allows(?User $user): bool
    {
        return $user instanceof User
            && $user->can(Permission::AccessApi)
            && $user->hasAppAccess()
            && ! $this->loginService->awaitingEmailConfirmation($user);
    }
}
