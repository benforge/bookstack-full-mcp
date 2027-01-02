<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\Deadline;

it('gives the milliseconds that remain before the deadline', function (): void {
    $deadline = Deadline::in(1000);

    expect($deadline->remaining())->toBeGreaterThan(990)->toBeLessThanOrEqual(1000);
    usleep(100_000);
    expect($deadline->remaining())->toBeGreaterThan(850)->toBeLessThanOrEqual(900);
});

it('gives 0 after the deadline, never less', function (): void {
    $deadline = Deadline::in(20);
    usleep(40_000);

    expect($deadline->remaining())->toBe(0)
        ->and(Deadline::in(0)->remaining())->toBe(0);
});
