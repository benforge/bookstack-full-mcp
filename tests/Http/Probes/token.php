<?php

declare(strict_types=1);

use BookStackFullMcp\Http\RevokeController;
use BookStackFullMcp\Http\TokenController;
use BookStackFullMcp\Module\Endpoints;
use BookStackFullMcp\OAuth\GrantStore;
use BookStackFullMcp\OAuth\Schema;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use League\OAuth2\Server\AuthorizationServer;

require_once __DIR__ . '/../bin/host.php';

$app = bootBookStackFixture(httpFixtureArgument(1));
$check = httpFixtureArgument(2);

if ($check === 'issuer') {
    config(['app.url' => 'https://bookstack.example.test/wiki///']);
    $result = [Endpoints::issuer()];
} elseif ($check === 'transaction') {
    $request = Request::create('/mcp-oauth/token', 'POST', ['grant_type' => 'unknown']);
    $response = (new TokenController())($request, $app->make(AuthorizationServer::class));
    $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    $result = [$response->getStatusCode(), is_array($body) ? $body['error'] : null, DB::transactionLevel()];
} else {
    // Record the token tables that the controller reads and the order of the queries.
    $fields = ['token' => 'unknown', 'client_id' => 'client', 'token_type_hint' => 'refresh_token'];
    if ($check !== 'hint') {
        $fields[$check] = '';
    }
    $tables = [];
    DB::listen(static function (QueryExecuted $query) use (&$tables): void {
        if (str_contains($query->sql, Schema::REFRESH_TOKENS)) {
            $tables[] = 'refresh';
        }
        if (str_contains($query->sql, Schema::ACCESS_TOKENS)) {
            $tables[] = 'access';
        }
    });
    $request = Request::create('/mcp-oauth/revoke', 'POST', $fields);
    $response = (new RevokeController())($request, $app->make(GrantStore::class));
    $result = [$response->getStatusCode(), $response->getData(true), $tables];
}

echo json_encode($result, JSON_THROW_ON_ERROR);
