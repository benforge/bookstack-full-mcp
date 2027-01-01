<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use Closure;

/**
 * Calls the five account routes of BookStack as REST and as MCP, and reads the
 * state that a call leaves in BookStack.
 */
final class Accounts
{
    public const string SCOPE = 'mcp:read mcp:admin';

    private const array METHODS = ['list' => 'GET', 'create' => 'POST', 'read' => 'GET', 'update' => 'PUT', 'delete' => 'DELETE'];

    /** The values that differ between two accounts with the same data. */
    private const array VOLATILE = ['created_at', 'updated_at', 'last_activity_at', 'avatar_url'];

    public static function token(string $account): string
    {
        return OAuth::issue($account, self::SCOPE)->accessToken;
    }

    /**
     * The answer of the native REST API: the status, and the body. An error
     * body keeps its message and validation details.
     *
     * @param array<array-key, mixed> $arguments
     *
     * @return array{int, array<array-key, mixed>}
     */
    public static function rest(string $account, string $action, array $arguments): array
    {
        $id = $arguments['id'] ?? null;
        unset($arguments['id']);
        $path = is_int($id) ? 'users/' . $id : 'users';

        if ($action === 'list' && $arguments !== []) {
            $path .= '?' . http_build_query($arguments);
            $arguments = [];
        }

        $response = Fixtures::get()->nativeAs($account, self::METHODS[$action], $path, $arguments);

        return match (true) {
            $response->status === 204 => [204, []],
            $response->status >= 400 => [$response->status, ['error' => ['message' => Json::string($response->json(), 'error.message') . $response->validationDetails()]]],
            default => [$response->status, $response->json()],
        };
    }

    /**
     * The answer of an MCP tool, as the status and the body that REST gives.
     * A tool error has the status and the message of the BookStack error.
     *
     * @param array<array-key, mixed> $arguments
     *
     * @return array{int, array<array-key, mixed>}
     */
    public static function mcp(string $token, string $action, array $arguments): array
    {
        return self::answer(self::response($token, $action, $arguments));
    }

    /** @param array<array-key, mixed> $arguments */
    public static function response(string $token, string $action, array $arguments): HttpResponse
    {
        return Mcp::callTool($token, 'bookstack_users_' . $action, self::named($arguments));
    }

    /** @return array{int, array<array-key, mixed>} */
    public static function answer(HttpResponse $response): array
    {
        $result = Mcp::result($response);

        if (Json::get($result, 'isError') !== true) {
            $structured = Json::get($result, 'structuredContent');

            return is_array($structured) ? [200, $structured] : [204, []];
        }

        $text = Json::string($result, 'content.0.text');

        return preg_match('/^BookStack returned HTTP (\d+): (.*)$/s', $text, $match) === 1
            ? [(int) $match[1], ['error' => ['message' => $match[2]]]]
            : [0, ['error' => ['message' => $text]]];
    }

    /**
     * @return Closure(string, array<string, mixed>=): array{int, array<array-key, mixed>}
     */
    public static function caller(string $via, string $account): Closure
    {
        if ($via === 'mcp') {
            $token = self::token($account);

            return static fn (string $action, array $arguments = []): array => self::mcp($token, $action, $arguments);
        }

        return static fn (string $action, array $arguments = []): array => self::rest($account, $action, $arguments);
    }

    /**
     * An answer without the values that differ between two accounts with the
     * same data: the account ID, the times and the avatar.
     *
     * @param array{int, array<array-key, mixed>} $answer
     *
     * @return array{int, array<array-key, mixed>}
     */
    public static function entry(array $answer): array
    {
        return [$answer[0], self::shape($answer[1])];
    }

    /**
     * @param array<array-key, mixed> $body
     *
     * @return array<array-key, mixed>
     */
    public static function shape(array $body): array
    {
        if (is_array($body['data'] ?? null)) {
            $body['data'] = array_map(static fn (mixed $user): mixed => is_array($user) ? self::shape($user) : $user, $body['data']);

            return $body;
        }

        if (! array_key_exists('email', $body)) {
            return $body;
        }

        foreach (self::VOLATILE as $key) {
            if (array_key_exists($key, $body)) {
                $body[$key] = gettype($body[$key]);
            }
        }

        $body['id'] = '<id>';
        $body['edit_url'] = preg_replace('#/settings/users/\d+#', '/settings/users/<id>', Json::string($body, 'edit_url'));

        return $body;
    }

    /**
     * What BookStack holds for one account: the answer of REST to the admin,
     * the row, the language and the roles. The password shows only if it
     * matches the one that the caller expects.
     *
     * @return array<string, mixed>
     */
    public static function state(int $id, ?string $password): array
    {
        $read = Fixtures::get()->nativeApi('GET', 'users/' . $id);
        $row = Database::rows('users', ['id' => $id])[0] ?? [];
        $hash = $row['password'] ?? null;

        return [
            'rest' => self::entry([$read->status, $read->json()]),
            'row' => array_intersect_key($row, array_flip(['name', 'email', 'external_auth_id', 'slug'])),
            'password' => $password !== null && is_string($hash) && password_verify($password, $hash),
            'language' => Database::rows('settings', ['setting_key' => 'user:' . $id . ':language'])[0]['value'] ?? null,
            'roles' => array_column(Database::rows('role_user', ['user_id' => $id]), 'role_id'),
        ];
    }

    /**
     * Every account and role link, as the admin sees them.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(): array
    {
        $list = Fixtures::get()->nativeApi('GET', 'users?count=500&sort=id')->json();
        $accounts = array_map(
            static fn (mixed $user): mixed => is_array($user) ? array_diff_key($user, array_flip(['updated_at', 'last_activity_at'])) : $user,
            Json::array($list, 'data'),
        );

        return ['accounts' => $accounts, 'roles' => Database::rows('role_user')];
    }

    public static function idOf(string $email): int
    {
        $list = Fixtures::get()->nativeApi('GET', 'users?' . http_build_query(['filter' => ['email' => $email]]))->json();

        return Json::int($list, 'data.0.id');
    }

    /**
     * @param array<array-key, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private static function named(array $arguments): array
    {
        $named = [];
        foreach ($arguments as $key => $value) {
            $named[(string) $key] = $value;
        }

        return $named;
    }
}
