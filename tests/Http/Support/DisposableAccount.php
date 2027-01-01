<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use Closure;

/**
 * A BookStack account with its own role, which only one test uses. The test
 * writes its MCP access tokens in the module tables, without a consent, and
 * deletes the account and its role at the end.
 */
final readonly class DisposableAccount
{
    private function __construct(
        public int $id,
        public int $roleId,
        public string $name,
    ) {
    }

    /**
     * Runs the check with a new account whose role has the permissions, then
     * deletes the account and the role.
     *
     * @param list<string> $permissions the system permissions of the role
     * @param Closure(self): void $check
     * @param ?string $name the name of the account and of its role, or null
     *                      for a random name
     */
    public static function with(array $permissions, Closure $check, ?string $name = null): void
    {
        $account = self::create($permissions, $name ?? 'HTTP Disposable ' . bin2hex(random_bytes(4)));

        try {
            $check($account);
        } finally {
            Fixtures::get()->nativeApi('DELETE', 'users/' . $account->id);
            Fixtures::get()->nativeApi('DELETE', 'roles/' . $account->roleId);
        }
    }

    /** A usable access token of the account for the scopes, separated by spaces. */
    public function token(string $scope): string
    {
        return self::tokenFor($this->id, $scope);
    }

    /**
     * A usable access token of any account for the scopes, separated by
     * spaces, without a consent.
     */
    public static function tokenFor(int $userId, string $scope): string
    {
        $fixtures = Fixtures::get();
        $token = bin2hex(random_bytes(32));
        Database::insert('full_mcp_access_tokens', [
            'fingerprint' => hash('sha256', $token),
            'user_id' => $userId,
            'client_id' => $fixtures->preregisteredClient()->id,
            'scopes' => json_encode(explode(' ', $scope), JSON_THROW_ON_ERROR),
            'resource' => $fixtures->resource(),
            'expires_at' => '2099-01-01 00:00:00',
            'revoked' => 0,
        ]);

        return $token;
    }

    /** @param list<string> $permissions */
    private static function create(array $permissions, string $name): self
    {
        $fixtures = Fixtures::get();
        $role = $fixtures->nativeApi('POST', 'roles', ['display_name' => $name, 'permissions' => $permissions]);
        $roleId = Json::int($role->json(), 'id');
        $user = $fixtures->nativeApi('POST', 'users', [
            'name' => $name,
            'email' => 'http-disposable-' . bin2hex(random_bytes(6)) . '@example.test',
            'password' => bin2hex(random_bytes(12)),
            'roles' => [$roleId],
            'send_invite' => false,
        ]);

        return new self(Json::int($user->json(), 'id'), $roleId, $name);
    }
}
