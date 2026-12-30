<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

final class RoleCatalog
{
    /** @return list<CatalogEntry> */
    public static function entries(): array
    {
        $tools = new CrudCatalog('roles', 'role', scope: Scopes::ADMIN);
        $needs = AdminAccess::requires('Manage roles & role permissions');

        return [
            $tools->listing('roles', '{"display_name:like": "%Support%"}', 'List BookStack roles. ' . $needs),
            $tools->read('Read a BookStack role, its permissions and its members. ' . $needs),
            $tools->create('Create a BookStack role. ' . $needs . ' BookStack ignores unknown permission names.', static fn (JsonSchema $schema): array => self::fields($schema, true)),
            $tools->update('Update a BookStack role. ' . $needs . ' Read the role first. A permissions list replaces the full list. An empty list clears it. BookStack ignores unknown names and keeps the five core Admin permissions. Changes apply immediately to every account with the role, including the signed-in account.', static fn (JsonSchema $schema): array => self::fields($schema, false)),
            $tools->delete('Delete a BookStack role permanently. ' . $needs . ' This removes the role from its members and removes its content permissions. BookStack protects Admin, Public and the default registration role.'),
        ];
    }

    /** @return array<string, Type> */
    private static function fields(JsonSchema $schema, bool $create): array
    {
        $name = $schema->string()->min(3)->max(180)->description('The role name.');

        return [
            'display_name' => $create ? $name->required() : $name,
            'description' => $schema->string()->max(180)->description('The purpose of the role.'),
            'mfa_enforced' => $schema->boolean()->description('Require multi-factor authentication for members.'),
            'external_auth_id' => $schema->string()->max(180)->description('The external authentication ID of the role.'),
            'permissions' => $schema->array()->items($schema->string())->description('BookStack permission names. A new role that has no list gets no permissions. Omit this list on update to keep the current permissions.'),
        ];
    }
}
