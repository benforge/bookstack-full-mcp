<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Doubles\RecordingBookStackGateway;
use BookStackFullMcp\Tools\Operation;
use BookStackFullMcp\Tools\ToolRegistry;
use BookStackFullMcp\Tools\UnknownTool;

it('refuses a tool that is not in the catalog before any BookStack call', function (): void {
    $gateway = new RecordingBookStackGateway();
    $registry = new ToolRegistry($gateway, new Operation('read_page', 'GET', 'pages/{id}'));

    expect(fn (): mixed => $registry->call('delete_everything', []))
        ->toThrow(UnknownTool::class, 'Unknown tool "delete_everything".')
        ->and($gateway->calls)->toBe([]);
});

it('sends a catalog tool to BookStack', function (): void {
    $gateway = new RecordingBookStackGateway();
    $operation = new Operation('read_page', 'GET', 'pages/{id}');
    $registry = new ToolRegistry($gateway, $operation);

    $registry->call('read_page', ['id' => 1]);

    expect($gateway->calls)->toBe([[$operation, ['id' => 1]]]);
});
