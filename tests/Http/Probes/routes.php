<?php

declare(strict_types=1);

use BookStackFullMcp\Http\AppendIssuer;
use BookStackFullMcp\Http\RequireSignIn;
use BookStackFullMcp\Module\Endpoints;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\RedirectResponse;

require_once __DIR__ . '/../bin/host.php';

$app = bootBookStackFixture(httpFixtureArgument(1));
$router = $app->make(Router::class);

$login = (new Pipeline($app))->send(Request::create('/mcp-oauth/authorize'))
    ->through([AppendIssuer::class, RequireSignIn::class])
    ->thenReturn();

if (! $login instanceof RedirectResponse) {
    throw new RuntimeException('Expected a sign-in redirect.');
}

$request = Request::create('/mcp', 'POST', server: ['HTTP_ACCEPT' => 'text/event-stream, application/json']);
$response = $router->dispatch($request);

config(['app.url' => '']);
try {
    Endpoints::issuer();
} catch (LogicException $exception) {
    $error = $exception->getMessage();
}

echo json_encode([
    'login' => $login->headers->get('Location'),
    'accept' => $request->headers->get('Accept'),
    'status' => $response->getStatusCode(),
    'challenge' => $response->headers->get('WWW-Authenticate'),
    'error' => $error ?? null,
], JSON_THROW_ON_ERROR);
