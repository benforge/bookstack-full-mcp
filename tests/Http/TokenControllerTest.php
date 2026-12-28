<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use Illuminate\Database\QueryException;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;

it('rolls back a failed rotation before it propagates the database error', function (): void {
    $fixtures = Fixtures::get();
    $client = $fixtures->preregisteredClient();
    $tokens = OAuth::issue('reader', OAuth::READ, $client);
    $process = (new PendingProcess(new Factory()))->input($tokens->refreshToken);

    $result = Database::withBlockedAccessTokenRevocation($tokens->accessToken, static fn () => $process->run([
        'php', __DIR__ . '/Probes/refresh.php', $fixtures->instancePath(), $client->id,
    ]));

    expect($result->exitCode())->toBe(0)
        ->and($result->output())->toBe(QueryException::class . ' 0')
        ->and(OAuth::refresh($tokens->refreshToken, ['client_id' => $client->id])->status)->toBe(200);
});
