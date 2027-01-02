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

/*
 * hrtime(true) gives a float on a 32-bit PHP, and the nanoseconds of the
 * clock pass 2^31 - 1 after 2.1 s. The module reads the clock as whole
 * seconds and nanoseconds (hrtime()), which are integers on each platform.
 */
it('computes the time that remains from the seconds and nanoseconds of the clock', function (array $clock, int $milliseconds): void {
    expect(Deadline::from([2_147_483_000, 999_999_999], 5000)->remainingAt($clock))->toBe($milliseconds);
})->with([
    'at the start' => [[2_147_483_000, 999_999_999], 5000],
    'after 1 nanosecond' => [[2_147_483_001, 0], 4999],
    'after 1 millisecond' => [[2_147_483_001, 999_999], 4999],
    'after 1.000001 milliseconds' => [[2_147_483_001, 1_000_000], 4998],
    'after 2.5 seconds' => [[2_147_483_003, 499_999_999], 2500],
    '1 nanosecond before the deadline' => [[2_147_483_005, 999_999_998], 0],
    'at the deadline' => [[2_147_483_005, 999_999_999], 0],
    'after the deadline' => [[2_147_483_006, 500_000_000], 0],
    'long after the deadline' => [[2_147_483_600, 0], 0],
]);

it('carries the nanoseconds of a deadline to the next second', function (array $start, int $milliseconds, array $clock, int $remaining): void {
    expect(Deadline::from($start, $milliseconds)->remainingAt($clock))->toBe($remaining);
})->with([
    'no carry' => [[3, 0], 1999, [4, 998_000_000], 1],
    'a carry' => [[3, 500_000_000], 1999, [5, 498_000_000], 1],
    'a carry to a whole second' => [[3, 1_000_000], 999, [4, 0], 0],
    'no time' => [[3, 999_999_999], 0, [3, 999_999_999], 0],
    'a negative time' => [[3, 0], -1500, [3, 0], 0],
]);
