<?php

declare(strict_types=1);

use BookStackFullMcp\Http\AppendIssuer;
use BookStackFullMcp\Module\Endpoints;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\RedirectResponse;

require_once __DIR__ . '/../bin/host.php';

$app = bootBookStackFixture(httpFixtureArgument(1));
$check = httpFixtureArgument(2);

if ($check === 'redirect') {
    $response = (new AppendIssuer())->handle(
        Request::create('/mcp-oauth/authorize'),
        static fn (Request $request): RedirectResponse => new RedirectResponse('/other?state=example'),
    );
    $result = $response->headers->get('Location');
} elseif ($check === 'mcp') {
    $request = Request::create('/mcp', 'POST', server: ['HTTP_ACCEPT' => 'text/event-stream, application/json']);
    $response = $app->make(Router::class)->dispatch($request);
    $result = [
        'accept' => $request->headers->get('Accept'),
        'status' => $response->getStatusCode(),
        'challenge' => $response->headers->get('WWW-Authenticate'),
    ];
} else {
    config(['app.url' => '']);
    try {
        $result = Endpoints::issuer();
    } catch (LogicException $exception) {
        $result = $exception->getMessage();
    }
}

echo json_encode($result, JSON_THROW_ON_ERROR);
