<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;

it('preserves the request context and separates route, query, JSON and file arguments', function (): void {
    $fixtures = Fixtures::get();
    $result = (new PendingProcess(new Factory()))->run([
        'php',
        __DIR__ . '/Probes/routing.php',
        $fixtures->instancePath(),
        (string) $fixtures->userId('writer'),
        (string) $fixtures->pageId('writer_only'),
    ]);

    expect($result->exitCode())->toBe(0, $result->errorOutput());
    expect(json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR))->toBe([
        'read' => [
            'uri' => '/api/probe/42?id=3&page=2',
            'query' => ['id' => '3', 'page' => '2'],
            'accept' => 'application/json',
            'address' => '192.0.2.41',
            'facade' => true,
            'middleware' => [true, true],
        ],
        'restored' => true,
        'write' => ['query' => [], 'body' => ['name' => 'Report'], 'file' => true],
        'stream' => '',
        'exportStatus' => 200,
    ]);
});
