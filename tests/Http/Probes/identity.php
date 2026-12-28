<?php

declare(strict_types=1);

/*
 * Checks in one reused Laravel application that the MCP authentication
 * middleware binds the identity for its request only. The built-in HTTP server
 * boots the application for each request, so the HTTP checks cannot show this.
 *
 * The probe boots the test instance once and sends one MCP request with the
 * access token through the middleware. It prints as JSON the status of the
 * response, the account of the identity that the next handler gets, and if the
 * container still has an identity after the request.
 *
 * Usage: php identity.php <instance-path> <token-file>
 *   The token file contains only the access token. The probe never prints it.
 */

use BookStackFullMcp\BookStack\Identity;
use BookStackFullMcp\Http\McpAuthenticate;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__ . '/../bin/host.php';

$app = bootBookStackFixture(httpFixtureArgument(1));
$token = file_get_contents(httpFixtureArgument(2));
if ($token === false) {
    throw new RuntimeException('The probe cannot read the token file.');
}

$request = Request::create('/mcp', 'POST', server: [
    'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
    'CONTENT_TYPE' => 'application/json',
], content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], JSON_THROW_ON_ERROR));
$account = null;
$response = $app->make(McpAuthenticate::class)->handle($request, static function () use ($app, &$account): Response {
    $account = $app->make(Identity::class)->user->getAuthIdentifier();

    return new Response('', 204);
});

echo json_encode([
    'status' => $response->getStatusCode(),
    'account' => $account,
    'identity after' => $app->bound(Identity::class),
], JSON_THROW_ON_ERROR) . PHP_EOL;
