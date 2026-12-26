<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Script;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;

it('fails a fixture script on an uncaught exception after boot', function (): void {
    $arguments = [Fixtures::get()->instancePath(), 'missing-account'];
    $path = __DIR__ . '/bin/grant-state.php';
    $result = (new PendingProcess(new Factory()))->run(['php', $path, ...$arguments]);

    expect($result->exitCode())->not->toBe(0)
        ->and($result->errorOutput())->toContain('Missing fixture argument 3.');

    expect(fn (): string => Script::run('grant-state.php', $arguments))
        ->toThrow(RuntimeException::class, 'Missing fixture argument 3.');
});
