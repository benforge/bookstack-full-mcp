<?php

declare(strict_types=1);

/*
 * Rotates a refresh token through the token endpoint of the module, with
 * listeners on the authorization server. Prints the status of the response,
 * then the names of the events and the identifiers of their tokens, as JSON.
 *
 * Usage: php refresh-events.php <instance> <client-id>, with the refresh
 * token on STDIN.
 */

use BookStackFullMcp\Http\TokenController;
use Illuminate\Http\Request;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\RequestAccessTokenEvent;
use League\OAuth2\Server\RequestEvent;
use League\OAuth2\Server\RequestRefreshTokenEvent;

require_once __DIR__ . '/../bin/host.php';

$app = bootBookStackFixture(httpFixtureArgument(1));
$server = $app->make(AuthorizationServer::class);
$events = [];
$server->getEmitter()->subscribeTo(RequestEvent::ACCESS_TOKEN_ISSUED, static function (RequestAccessTokenEvent $event) use (&$events): void {
    $events[] = [$event->eventName(), $event->getAccessToken()->getIdentifier()];
});
$server->getEmitter()->subscribeTo(RequestEvent::REFRESH_TOKEN_ISSUED, static function (RequestRefreshTokenEvent $event) use (&$events): void {
    $events[] = [$event->eventName(), $event->getRefreshToken()->getIdentifier()];
});

$response = (new TokenController())(Request::create('/mcp-oauth/token', 'POST', [
    'grant_type' => 'refresh_token',
    'client_id' => httpFixtureArgument(2),
    'refresh_token' => stream_get_contents(STDIN),
]), $server);

echo json_encode(['status' => $response->getStatusCode(), 'body' => $response->getContent(), 'events' => $events], JSON_THROW_ON_ERROR);
