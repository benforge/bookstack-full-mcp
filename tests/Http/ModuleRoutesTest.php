<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;

it('preserves the login redirect, prioritizes JSON on MCP and rejects a missing issuer', function (): void {
    $fixtures = Fixtures::get();
    $result = (new PendingProcess(new Factory()))->run(['php', __DIR__ . '/Probes/routes.php', $fixtures->instancePath()]);

    expect($result->exitCode())->toBe(0);
    expect(json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR))->toBe([
        'login' => $fixtures->baseUrl() . '/login',
        'accept' => 'application/json, text/event-stream',
        'status' => 401,
        'challenge' => 'Bearer resource_metadata="' . $fixtures->baseUrl() . '/.well-known/oauth-protected-resource/mcp"',
        'error' => 'BookStack has no APP_URL.',
    ]);
});
