<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use BookStackFullMcp\Module\Endpoints;
use BookStackFullMcp\OAuth\League\ClientEntity;
use BookStackFullMcp\OAuth\League\ScopeEntity;
use BookStackFullMcp\OAuth\League\Scopes;
use BookStackFullMcp\OAuth\League\UserEntity;
use BookStackFullMcp\OAuth\ResourceContext;
use BookStackFullMcp\OAuth\Scopes as McpScopes;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Consent in the BookStack session. The routes are in the "web" and "auth"
 * groups of BookStack, so the native login and CSRF protection apply. Each
 * request asks for consent, and the page lists every scope, so the write
 * scope always gets its own decision.
 */
final class AuthorizeController
{
    private const string SESSION_PREFIX = 'bookstack-full-mcp.authorization.';

    public function show(Request $request, AuthorizationServer $server): Response
    {
        try {
            $authorization = $server->validateAuthorizationRequest(Psr::request($request));
        } catch (OAuthServerException $exception) {
            return Psr::error($exception);
        }

        $key = Str::random(40);
        $request->session()->put(self::SESSION_PREFIX . $key, [
            'request' => serialize($authorization),
            'resource' => Endpoints::resource(),
        ]);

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
        $pending = is_string($key) ? $request->session()->pull(self::SESSION_PREFIX . $key) : null;
        $serialized = is_array($pending) ? ($pending['request'] ?? null) : null;
        $resource = is_array($pending) ? ($pending['resource'] ?? null) : null;
        $authorization = self::pendingRequest($serialized);
        $userId = self::userIdentifier($request->user());

        if ($authorization === null || !is_string($resource) || $userId === null) {
            return response()->json(['error' => 'invalid_request', 'error_description' => 'No pending authorization.'], 400);
        }

        $context->resource = $resource;
        $authorization->setUser(new UserEntity($userId));
        $authorization->setAuthorizationApproved($request->input('decision') === 'approve');

        try {
            return Psr::response($server->completeAuthorizationRequest($authorization, Psr::newResponse()));
        } catch (OAuthServerException $exception) {
            return Psr::error($exception);
        }
    }

    private static function pendingRequest(mixed $serialized): ?AuthorizationRequestInterface
    {
        $authorization = is_string($serialized)
            ? unserialize($serialized, ['allowed_classes' => [AuthorizationRequest::class, ClientEntity::class, ScopeEntity::class]])
            : null;

        return $authorization instanceof AuthorizationRequestInterface ? $authorization : null;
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
