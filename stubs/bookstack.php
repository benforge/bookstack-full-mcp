<?php

/*
 * Signatures of the BookStack v26.12.1 classes that the module uses. The host
 * provides the real classes. PHPStan reads this file only to know them.
 * https://github.com/BookStackApp/BookStack/tree/v26.12.1/app
 */

namespace BookStack\Permissions {
    enum Permission: string
    {
        case AccessApi = 'access-api';
    }
}

namespace BookStack\Users\Models {
    use BookStack\Permissions\Permission;
    use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
    use Illuminate\Database\Eloquent\Model;

    /**
     * @property int $id
     * @property string $name
     */
    class User extends Model implements AuthenticatableContract
    {
        use \Illuminate\Auth\Authenticatable;

        public function can(string|Permission $permission): bool
        {
            return false;
        }

        public function hasAppAccess(): bool
        {
            return false;
        }
    }
}

namespace BookStack\Access {
    use BookStack\Users\Models\User;

    class LoginService
    {
        public function awaitingEmailConfirmation(User $user): bool
        {
            return false;
        }
    }
}

namespace BookStack\Api {
    use Illuminate\Auth\GuardHelpers;
    use Illuminate\Contracts\Auth\Authenticatable;
    use Illuminate\Contracts\Auth\Guard;

    class ApiTokenGuard implements Guard
    {
        use GuardHelpers;

        public function user(): ?Authenticatable
        {
            return $this->user;
        }

        /**
         * @param array<string, mixed> $credentials
         */
        public function validate(array $credentials = []): bool
        {
            return false;
        }
    }
}

namespace BookStack\Theming {
    class ThemeEvents
    {
        const APP_BOOT = 'app_boot';
        const ROUTES_REGISTER_WEB_AUTH = 'routes_register_web_auth';
    }
}

namespace BookStack\Facades {
    use Illuminate\Console\Command;

    class Theme
    {
        public static function listen(string $event, callable $action): void
        {
        }

        public static function registerCommand(Command $command): void
        {
        }
    }
}
