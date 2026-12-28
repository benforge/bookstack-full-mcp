<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use BookStackFullMcp\Module\Endpoints;
use BookStackFullMcp\OAuth\League\Scopes;
use BookStackFullMcp\OAuth\League\UserEntity;
use BookStackFullMcp\OAuth\ResourceContext;
use BookStackFullMcp\OAuth\Scopes as McpScopes;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Consent in the BookStack session. The routes are in the "web" and "auth"
 * groups of BookStack, so the native login and CSRF protection apply. A
 * visitor without an account goes to the sign-in first, also with public
 * access. Each request asks for consent. The page describes each scope that
 * the client asks for, and one decision approves or denies all of them. The
 * session keeps the 10 most recent consents that wait for a decision.
 */
final class AuthorizeController
{
    /** The pending authorizations of the session, by key, the oldest first. */
    private const string SESSION_KEY = 'bookstack-full-mcp.authorization';

    private const int PENDING_LIMIT = 10;

    public function show(Request $request, AuthorizationServer $server): Response
    {
        $psr = Psr::request($request);
        try {
            $authorization = $server->validateAuthorizationRequest($psr);
        } catch (OAuthServerException $exception) {
            return Psr::error($exception);
        }

        $key = Str::random(40);
        self::rememberPending($request, $key, PendingAuthorization::sessionData($psr, Endpoints::resource()));

        $client = $authorization->getClient();
        $user = $request->user();
        $fields = ['authorization' => $key];

        $consent = [];
        $consent['clientName'] = $client->getName();
        $consent['clientId'] = $client->getIdentifier();
        $consent['userName'] = self::userName($user);
        $consent['scopes'] = array_intersect_key(McpScopes::DESCRIPTIONS, array_flip(Scopes::names($authorization->getScopes())));
        $consent['action'] = Endpoints::authorization();
        $consent['approve'] = $fields + ['decision' => 'approve'];
        $consent['deny'] = $fields + ['decision' => 'deny'];

        return response()->view('bookstack-full-mcp::consent', $consent);
    }

    public function decide(Request $request, AuthorizationServer $server, ResourceContext $context): Response
    {
        $key = $request->input('authorization');
        $pending = PendingAuthorization::fromSession(is_string($key) ? $request->session()->pull(self::SESSION_KEY . '.' . $key) : null);
        $userId = self::userIdentifier($request->user());

        if (! $pending instanceof PendingAuthorization || $userId === null) {
            return response()->json(['error' => 'invalid_request', 'error_description' => 'No pending authorization.'], 400);
        }

        $context->resource = $pending->resource;
        try {
            $authorization = $server->validateAuthorizationRequest($pending->request(Endpoints::authorization()));
            $authorization->setUser(new UserEntity($userId));
            $authorization->setAuthorizationApproved($request->input('decision') === 'approve');

            return Psr::response($server->completeAuthorizationRequest($authorization, Psr::newResponse()));
        } catch (OAuthServerException $exception) {
            return Psr::error($exception);
        }
    }

    /**
     * Adds the pending authorization to the session and keeps only the most
     * recent ones. A decision on a removed authorization finds nothing.
     *
     * @param array<string, mixed> $data
     */
    private static function rememberPending(Request $request, string $key, array $data): void
    {
        $pending = $request->session()->get(self::SESSION_KEY);
        $pending = is_array($pending) ? $pending : [];
        $pending[$key] = $data;

        $request->session()->put(self::SESSION_KEY, array_slice($pending, -self::PENDING_LIMIT, preserve_keys: true));
    }

    /** @return non-empty-string|null */
    private static function userIdentifier(mixed $user): ?string
    {
        $id = $user instanceof Authenticatable ? $user->getAuthIdentifier() : null;

        return (is_int($id) || is_string($id)) && $id !== '' ? (string) $id : null;
    }

    private static function userName(mixed $user): string
    {
        return is_object($user) && isset($user->name) && is_string($user->name) ? $user->name : '';
    }
}
