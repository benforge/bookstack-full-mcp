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
 * the client asks for, and one decision approves or denies all of them.
 */
final class AuthorizeController
{
    private const string SESSION_PREFIX = 'bookstack-full-mcp.authorization.';

    public function show(Request $request, AuthorizationServer $server): Response
    {
        $psr = Psr::request($request);
        try {
            $authorization = $server->validateAuthorizationRequest($psr);
        } catch (OAuthServerException $exception) {
            return Psr::error($exception);
        }

        $key = Str::random(40);
        $request->session()->put(self::SESSION_PREFIX . $key, PendingAuthorization::sessionData($psr, Endpoints::resource()));

        $client = $authorization->getClient();
        $user = $request->user();
        $fields = ['authorization' => $key];

        return response()->view('bookstack-full-mcp::consent', [
            'clientName' => $client->getName(),
            'clientId' => $client->getIdentifier(),
            'userName' => self::userName($user),
            'scopes' => array_intersect_key(McpScopes::DESCRIPTIONS, array_flip(Scopes::names($authorization->getScopes()))),
            'action' => Endpoints::authorization(),
            'approve' => $fields + ['decision' => 'approve'],
            'deny' => $fields + ['decision' => 'deny'],
        ]);
    }

    public function decide(Request $request, AuthorizationServer $server, ResourceContext $context): Response
    {
        $key = $request->input('authorization');
        $pending = PendingAuthorization::fromSession(is_string($key) ? $request->session()->pull(self::SESSION_PREFIX . $key) : null);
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
