<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;

/*
 * The module deletes the grants of an account only for the "user_delete"
 * activity. BookStack also logs other activities about an account.
 */

it('keeps the grants of an account when BookStack logs another activity about it', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::issue('reader', OAuth::READ)->accessToken;

    $result = (new PendingProcess(new Factory()))->run([
        'php', __DIR__ . '/Probes/user-activity.php', $fixtures->instancePath(), (string) $fixtures->userId('reader'),
    ]);

    expect($result->exitCode())->toBe(0, $result->errorOutput())
        ->and(Mcp::legacy($token, 'tools/list')->status)->toBe(200);
});
