<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;

it('checks book covers after cached middleware with book rights alone', function (): void {
    $host = Fixtures::get();
    $result = (new PendingProcess(new Factory()))->run([
        'php',
        __DIR__ . '/Probes/cover.php',
        $host->instancePath(),
        (string) $host->userId('importer'),
        (string) $host->roleId('importer'),
        (string) $host->bookId(),
    ]);

    expect($result->exitCode())->toBe(0, $result->errorOutput());
    expect(json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR))->toBe([
        'update' => 'BookStack cannot read the file as an image. Send a complete JPEG, PNG, GIF, WebP or AVIF file.',
        'create' => [422, ''],
        'settings' => [[512, 512, true], [512, 512, true]],
    ]);
});
