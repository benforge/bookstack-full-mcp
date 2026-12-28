<?php

declare(strict_types=1);

use BookStackFullMcp\Http\TokenController;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use League\OAuth2\Server\AuthorizationServer;

require_once __DIR__ . '/../bin/host.php';

$app = bootBookStackFixture(httpFixtureArgument(1));
$request = Request::create('/mcp-oauth/token', 'POST', [
    'grant_type' => 'refresh_token',
    'client_id' => httpFixtureArgument(2),
    'refresh_token' => stream_get_contents(STDIN),
]);

// Inspect the connection before PHP closes it and rolls back any open transaction.
try {
    (new TokenController())($request, $app->make(AuthorizationServer::class));
} catch (QueryException $exception) {
    echo $exception::class . ' ' . DB::transactionLevel();
}
