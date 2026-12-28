<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\TokenSet;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;

/**
 * Gives each unused code of the user the resource, as a code issued before a
 * change of the address of the MCP server would have.
 */
function httpRebindUnusedCodes(string $user, string $resource): void
{
    $statement = Database::pdo()->prepare('UPDATE `' . Fixtures::get()->database()['prefix'] . 'full_mcp_auth_codes` SET `resource` = ? WHERE `user_id` = ? AND `revoked` = 0');
    $statement->execute([$resource, Fixtures::get()->userId($user)]);

    expect($statement->rowCount())->toBeGreaterThan(0);
}

it('refuses the exchange of a code for another resource than the resource of the code, and keeps the code usable', function (): void {
    $code = OAuth::code('second', OAuth::READ);
    httpRebindUnusedCodes('second', 'https://other.example.test/mcp');

    $refused = OAuth::exchange($code['code'], $code['verifier']);
    httpRebindUnusedCodes('second', Fixtures::get()->resource());
    $exchanged = OAuth::exchange($code['code'], $code['verifier']);

    expect($refused->status)->toBe(400)
        ->and(Json::get($refused->json(), 'error'))->toBe('invalid_target')
        ->and($exchanged->status)->toBe(200);
});

it('tells the listeners of the authorization server about the access token and the refresh token of a rotation', function (): void {
    $fixtures = Fixtures::get();
    $client = $fixtures->preregisteredClient();
    $tokens = OAuth::issue('reader', OAuth::READ, $client);

    $result = (new PendingProcess(new Factory()))->input($tokens->refreshToken)->run([
        'php', __DIR__ . '/Probes/refresh-events.php', $fixtures->instancePath(), $client->id,
    ]);

    expect($result->exitCode())->toBe(0, $result->errorOutput());
    $decoded = json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);
    $output = is_array($decoded) ? $decoded : [];
    $body = json_decode(Json::string($output, 'body'), true, flags: JSON_THROW_ON_ERROR);
    $rotated = TokenSet::from(is_array($body) ? $body : []);

    expect(Json::get($output, 'status'))->toBe(200)
        ->and(Json::get($output, 'events'))->toBe([
            ['access_token.issued', $rotated->accessToken],
            ['refresh_token.issued', $rotated->refreshToken],
        ]);
});
