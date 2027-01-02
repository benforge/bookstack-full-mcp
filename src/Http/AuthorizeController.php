<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use BookStackFullMcp\Module\Endpoints;
use BookStackFullMcp\OAuth\League\Scopes;
use BookStackFullMcp\OAuth\League\UserEntity;
use BookStackFullMcp\OAuth\RedirectSite;
use BookStackFullMcp\OAuth\ResourceContext;
use BookStackFullMcp\OAuth\Scopes as McpScopes;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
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

    /**
     * The consent page. RequireSignIn runs first, so the visitor has a
     * BookStack account.
     */
    public function show(Request $request, AuthorizationServer $server, ResourceContext $context): Response
    {
        $user = $request->user() ?? throw new AuthenticationException();
        $context->forConsent = true;
        $psr = Psr::request($request);
        try {
            $authorization = $server->validateAuthorizationRequest($psr);
        } catch (OAuthServerException $exception) {
            return Psr::error($exception);
        }

        $redirectUri = self::redirectUri($authorization);
        $key = self::rememberPending($request, PendingAuthorization::sessionData($psr, Endpoints::resource(), $redirectUri));

        $client = $authorization->getClient();
        $site = RedirectSite::fromUri($redirectUri);
        $fields = ['authorization' => $key];

        return response()->view('bookstack-full-mcp::consent', [
            'clientName' => $client->getName(),
            'clientId' => $client->getIdentifier(),
            'userName' => $user->name,
            'redirectHost' => $site->host,
            'localRedirect' => $site->local,
            'scopes' => array_intersect_key(McpScopes::descriptions(), array_flip(Scopes::names($authorization->getScopes()))),
            'action' => Endpoints::authorization(),
            'approve' => $fields + ['decision' => 'approve'],
            'deny' => $fields + ['decision' => 'deny'],
        ]);
    }

    public function decide(Request $request, AuthorizationServer $server, ResourceContext $context): Response
    {
        $key = $request->input('authorization');
        $pending = PendingAuthorization::fromSession(is_string($key) ? $request->session()->pull(self::SESSION_KEY . '.' . $key) : null);
        $user = $request->user();

        if (! $pending instanceof PendingAuthorization || $user === null) {
            return response()->json(['error' => 'invalid_request', 'error_description' => 'No pending authorization.'], 400);
        }

        $context->forConsent = true;
        $context->resource = $pending->resource;
        try {
            $authorization = $server->validateAuthorizationRequest($pending->request(Endpoints::authorization()));
            if (self::redirectUri($authorization) !== $pending->redirectUri) {
                return response()->json(['error' => 'invalid_request', 'error_description' => 'The redirect address of the client changed after the consent page. Start the connection again from the client.'], 400);
            }

            $authorization->setUser(new UserEntity((string) $user->id));
            $authorization->setAuthorizationApproved($request->input('decision') === 'approve');

            return Psr::response($server->completeAuthorizationRequest($authorization, Psr::newResponse()));
        } catch (OAuthServerException $exception) {
            return Psr::error($exception);
        }
    }

    /**
     * The redirect URI where League sends the user after the decision.
     */
    private static function redirectUri(AuthorizationRequestInterface $authorization): string
    {
        return $authorization->getRedirectUri() ?? self::onlyRedirectUri($authorization->getClient());
    }

    /**
     * The redirect URI of a request without one. League accepts such a
     * request only when the client registered exactly one redirect URI, and
     * then sends the user to it.
     */
    private static function onlyRedirectUri(ClientEntityInterface $client): string
    {
        $registered = $client->getRedirectUri();

        return is_string($registered) ? $registered : $registered[0];
    }

    /**
     * Adds the pending authorization to the session and keeps only the most
     * recent ones. A decision on a removed authorization finds nothing.
     * Returns the key of the pending authorization.
     *
     * @param array<string, mixed> $data
     */
    private static function rememberPending(Request $request, array $data): string
    {
        $key = Str::random(40);
        $pending = $request->session()->get(self::SESSION_KEY);
        $pending = is_array($pending) ? $pending : [];
        $pending[$key] = $data;

        $request->session()->put(self::SESSION_KEY, array_slice($pending, -self::pendingLimit()));

        return $key;
    }

    /**
     * The number of pending authorizations that the session keeps. A method
     * and not a class constant: mutation testing runs no test for the value
     * of a constant.
     */
    private static function pendingLimit(): int
    {
        return 10;
    }
}
