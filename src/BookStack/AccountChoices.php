<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Permissions\Permission;
use BookStack\Users\Models\Role;
use BookStack\Users\Models\User;
use BookStackFullMcp\Tools\AccountLookup;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The account lookups that BookStack has no REST route for, as the account
 * of the MCP request. The choices of a content permission change follow
 * the permission form of BookStack: every role except Admin by display name
 * (PermissionFormData::rolesNotAssigned), and the user search for select
 * lists, with its access rule (UserSearchController::forSelect). Each item
 * gives its ID and name, and nothing else.
 */
final class AccountChoices
{
    /** @param array<string, mixed> $arguments */
    public static function read(AccountLookup $lookup, User $user, array $arguments): GatewayResult
    {
        if ($lookup === AccountLookup::OwnAccount) {
            return new GatewayResult(Response::HTTP_OK, self::item($user->id, $user->name));
        }

        if (!self::canChoose($user)) {
            // The refusal of forSelect, as the BookStack API gives it.
            return new GatewayResult(Response::HTTP_FORBIDDEN, ['error' => ['message' => trans('errors.permissionJson')]]);
        }

        return new GatewayResult(Response::HTTP_OK, [
            'roles' => self::roles(),
            'users' => self::users(self::search($arguments)),
        ]);
    }

    private static function canChoose(User $user): bool
    {
        $rights = $user->can(Permission::UsersManage)
            || $user->can(Permission::RestrictionsManageOwn)
            || $user->can(Permission::RestrictionsManageAll);

        return !$user->isGuest() && $rights;
    }

    /** @return list<array{id: int, name: string}> */
    private static function roles(): array
    {
        $roles = [];
        foreach (Role::query()->where('system_name', '!=', 'admin')->oldest('display_name')->get() as $role) {
            $roles[] = self::item($role->id, $role->display_name);
        }

        return $roles;
    }

    /**
     * The first 20 accounts by name. BookStack reads the text "0" as no
     * text, and "%%" matches every name.
     *
     * @return list<array{id: int, name: string}>
     */
    private static function users(string $search): array
    {
        $text = $search === '0' ? '' : $search;
        $query = User::query()->where('name', 'like', '%' . $text . '%')->oldest('name');
        $query->getQuery()->limit(20);

        $users = [];
        foreach ($query->get() as $user) {
            $users[] = self::item($user->id, $user->name);
        }

        return $users;
    }

    /**
     * The search text as the global middleware of BookStack trims it.
     *
     * @param array<string, mixed> $arguments
     */
    private static function search(array $arguments): string
    {
        $search = $arguments['search'] ?? '';

        return is_string($search) ? Str::trim($search) : '';
    }

    /** @return array{id: int, name: string} */
    private static function item(int $id, string $name): array
    {
        return ['id' => $id, 'name' => $name];
    }
}
