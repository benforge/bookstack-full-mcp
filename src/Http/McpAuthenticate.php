<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use BookStack\Access\LoginService;
use BookStack\Permissions\Permission;
use BookStack\Users\Models\User;
use BookStackFullMcp\BookStack\Identity;
use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Module\Endpoints;
use BookStackFullMcp\OAuth\GrantStore;
use BookStackFullMcp\OAuth\Scopes;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The single identity chain of the MCP endpoint, on each request: check the
 * bearer token and its resource, reload the BookStack account, check its API
 * access and email confirmation, then the scope of the JSON-RPC call. The
 * identity stays bound to this request only.
 */
final readonly class McpAuthenticate
{
    public function __construct(
        private Container $app,
        private GrantStore $store,
        private LoginService $loginService,
    ) {}

    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if ($token === null || $token === '') {
            return self::challenge(401, null);
        }

        $grant = $this->store->usableAccessToken($token);

        if ($grant === null || $grant->resource !== Endpoints::resource()) {
            return self::challenge(401, 'invalid_token');
        }

        $user = User::query()->find($grant->userId);

        if (!$user instanceof User) {
            return self::challenge(401, 'invalid_token');
        }

        if (!$user->can(Permission::AccessApi) || !$user->hasAppAccess() || $this->loginService->awaitingEmailConfirmation($user)) {
            return response()->json(['error' => 'forbidden', 'error_description' => 'The BookStack account has no API access.'], 403);
        }

        foreach (self::requiredScopes($request) as $scope) {
            if (!$grant->allows($scope)) {
                return self::challenge(403, 'insufficient_scope', implode(' ', array_unique([Scopes::READ, $scope])));
            }
        }

        $this->app->instance(Identity::class, new Identity($user, $grant->scopes));

        try {
            return $next($request);
        } finally {
            $this->app->forgetInstance(Identity::class);
        }
    }

    /**
     * Every MCP request needs the read scope. A tool of the catalog may need more.
     *
     * @return list<string>
     */
    private static function requiredScopes(Request $request): array
    {
        $body = json_decode($request->getContent(), true);
        $messages = is_array($body) && array_is_list($body) ? $body : [$body];
        $scopes = [Scopes::READ];

        foreach ($messages as $message) {
            $params = is_array($message) && ($message['method'] ?? null) === 'tools/call' ? ($message['params'] ?? null) : null;
            $name = is_array($params) ? ($params['name'] ?? null) : null;
            $entry = is_string($name) ? Catalog::find($name) : null;

            if ($entry !== null) {
                $scopes[] = $entry->scope;
            }
        }

        return array_values(array_unique($scopes));
    }

    private static function challenge(int $status, ?string $error, ?string $scope = null): Response
    {
        $parameters = [];

        if ($error !== null) {
            $parameters[] = 'error="' . $error . '"';
        }

        if ($scope !== null) {
            $parameters[] = 'scope="' . $scope . '"';
        }

        $parameters[] = 'resource_metadata="' . Endpoints::protectedResourceMetadata() . '"';

        return response()->json(['error' => $error ?? 'unauthorized'], $status, [
            'WWW-Authenticate' => 'Bearer ' . implode(', ', $parameters),
        ]);
    }
}
