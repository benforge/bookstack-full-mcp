<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use BookStack\Users\Models\User;
use BookStackFullMcp\BookStack\AccountAccess;
use BookStackFullMcp\BookStack\Identity;
use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\CatalogEntry;
use BookStackFullMcp\Mcp\ToolFamilies;
use BookStackFullMcp\Module\DataFolder;
use BookStackFullMcp\Module\Endpoints;
use BookStackFullMcp\OAuth\GrantStore;
use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\OAuth\StoredGrant;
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
        private AccountAccess $accountAccess,
        private DataFolder $data,
    ) {
    }

    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if ($token === null || $token === '') {
            return self::challenge(401, null, implode(' ', Scopes::initial()));
        }

        $grant = $this->accessGrant($token);
        if ($grant === null) {
            return self::challenge(401, 'invalid_token');
        }

        $user = User::query()->find($grant->userId);

        if (! $user instanceof User) {
            return self::challenge(401, 'invalid_token');
        }

        if (! $this->accountAccess->allows($user)) {
            return response()->json(['error' => 'forbidden', 'error_description' => 'The BookStack account has no API access.'], 403);
        }

        $missingScope = $this->missingScope($request, $grant);
        if ($missingScope !== null) {
            return self::challenge(403, 'insufficient_scope', implode(' ', [...$grant->scopes, $missingScope]));
        }

        return $this->withIdentity($request, $next, new Identity($user, $grant->scopes));
    }

    private function missingScope(Request $request, StoredGrant $grant): ?string
    {
        foreach ($this->requiredScopes($request) as $scope) {
            if (! $grant->allows($scope)) {
                return $scope;
            }
        }

        return null;
    }

    private function accessGrant(string $token): ?StoredGrant
    {
        $grant = $this->store->usableAccessToken($token);

        return $grant !== null && $grant->resource === Endpoints::resource() ? $grant : null;
    }

    /** @param Closure(Request): Response $next */
    private function withIdentity(Request $request, Closure $next, Identity $identity): Response
    {
        $this->app->instance(Identity::class, $identity);

        try {
            return $next($request);
        } finally {
            $this->app->forgetInstance(Identity::class);
        }
    }

    /**
     * Every MCP request needs the read scope. A tool of the catalog may need
     * more. A request that is one JSON-RPC message, which calls a tool that
     * this instance disables, needs no scope: the server refuses the call by
     * the name of its tool, and that refusal reads and writes no data. A list
     * of messages is no such request, even when it holds only such calls, and
     * neither is an object that decodes as a list.
     *
     * @return list<string>
     */
    private function requiredScopes(Request $request): array
    {
        $body = json_decode($request->getContent(), true);
        $isList = is_array($body) && array_is_list($body);
        $entries = array_map($this->calledTool(...), $isList ? $body : [$body]);

        return ! $isList && $this->disables($entries[0]) ? [] : $this->scopesOf($entries);
    }

    /**
     * @param list<CatalogEntry|null> $entries the tool of each message
     *
     * @return list<string>
     */
    private function scopesOf(array $entries): array
    {
        $scopes = [Scopes::READ];

        foreach ($entries as $entry) {
            if ($entry instanceof CatalogEntry && ! $this->disables($entry)) {
                $scopes[] = $entry->scope;
            }
        }

        return $scopes;
    }

    private function calledTool(mixed $message): ?CatalogEntry
    {
        if (! is_array($message) || ($message['method'] ?? null) !== 'tools/call') {
            return null;
        }

        $params = $message['params'] ?? null;
        $name = is_array($params) ? ($params['name'] ?? null) : null;

        return is_string($name) ? Catalog::find($name) : null;
    }

    private function disables(?CatalogEntry $entry): bool
    {
        return $entry instanceof CatalogEntry && ToolFamilies::disables($entry, $this->data->settings()->disabledToolFamilies);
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
