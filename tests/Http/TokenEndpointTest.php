<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Http;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;

it('explains why a code exchange without a resource failed', function (): void {
    $response = Http::send('POST', OAuth::endpoint('token_endpoint'), ['Accept' => 'application/json'], [
        'grant_type' => 'authorization_code',
    ]);

    expect($response->status)->toBe(400)
        ->and($response->json())->toBe([
            'error' => 'invalid_target',
            'error_description' => 'The resource parameter must name this MCP server.',
        ]);
});

it('rolls back before returning an OAuth error', function (): void {
    expect(tokenEndpointProbe('transaction'))->toBe([400, 'unsupported_grant_type', 0]);
});

it('removes all trailing slashes from the issuer', function (): void {
    expect(tokenEndpointProbe('issuer'))->toBe(['https://bookstack.example.test/wiki']);
});

it('rejects empty revocation fields before looking up the token', function (string $field): void {
    expect(tokenEndpointProbe($field))->toBe([400, ['error' => 'invalid_request'], []]);
})->with(['token', 'client_id']);

it('looks for a refresh token first when the client gives the refresh hint', function (): void {
    expect(tokenEndpointProbe('hint'))->toBe([200, [], ['refresh', 'access']]);
});

/** @return array<array-key, mixed> */
function tokenEndpointProbe(string $check): array
{
    $result = (new PendingProcess(new Factory()))->run([
        'php', __DIR__ . '/Probes/token.php', Fixtures::get()->instancePath(), $check,
    ]);

    expect($result->exitCode())->toBe(0);
    $data = json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);

    return is_array($data) ? $data : throw new RuntimeException('Expected an array from the token probe.');
}
