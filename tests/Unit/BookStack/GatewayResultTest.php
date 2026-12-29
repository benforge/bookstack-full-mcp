<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\GatewayResult;

it('gives the message of a BookStack API error', function (): void {
    $result = new GatewayResult(403, ['error' => ['code' => 403, 'message' => 'You do not have permission to perform the requested action.']]);

    expect($result->message())->toBe('You do not have permission to perform the requested action.');
});

it('gives the message of a BookStack JSON error without an error object', function (): void {
    // A failed move of a chapter answers with this body and HTTP 500.
    $result = new GatewayResult(500, ['message' => 'The selected book was not found', 'status' => 'error']);

    expect($result->message())->toBe('The selected book was not found');
});

it('gives the message of a BookStack permission refusal with an error string', function (): void {
    // The permission middleware of a BookStack controller answers with this body and HTTP 403.
    $result = new GatewayResult(403, ['error' => 'You do not have permission to perform the requested action.']);

    expect($result->message())->toBe('You do not have permission to perform the requested action.');
});

it('gives the start of a body without a message', function (): void {
    expect((new GatewayResult(500, ['status' => 'error']))->message())->toBe('{"status":"error"}')
        ->and((new GatewayResult(502, str_repeat('x', 300)))->message())->toBe(str_repeat('x', 200));
});
