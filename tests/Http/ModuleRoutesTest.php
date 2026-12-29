<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;

it('leaves a redirect without code or error unchanged in AppendIssuer', function (): void {
    expect(moduleRouteProbe('redirect'))->toBe('/other?state=example');
});

it('prioritizes JSON and challenges anonymous MCP requests in Bootstrap', function (): void {
    expect(moduleRouteProbe('mcp'))->toBe([
        'accept' => 'application/json, text/event-stream',
        'status' => 401,
        'challenge' => 'Bearer scope="mcp:read mcp:write", resource_metadata="' . Fixtures::get()->baseUrl() . '/.well-known/oauth-protected-resource/mcp"',
    ]);
});

it('rejects a missing APP_URL in Endpoints::issuer', function (): void {
    expect(moduleRouteProbe('issuer'))->toBe('BookStack has no APP_URL.');
});

function moduleRouteProbe(string $check): mixed
{
    $result = (new PendingProcess(new Factory()))->run([
        'php', __DIR__ . '/Probes/routes.php', Fixtures::get()->instancePath(), $check,
    ]);

    expect($result->exitCode())->toBe(0, $result->errorOutput());

    return json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);
}
