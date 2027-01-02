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
it('computes the time that remains from the seconds and nanoseconds of the clock', function (int $seconds, int $nanoseconds, int $milliseconds): void {
    expect(Deadline::from([2_147_483_000, 999_999_999], 5000)->remainingAt([$seconds, $nanoseconds]))->toBe($milliseconds);
})->with([
    'at the start' => [2_147_483_000, 999_999_999, 5000],
    'after 1 nanosecond' => [2_147_483_001, 0, 4999],
    'after 1 millisecond' => [2_147_483_001, 999_999, 4999],
    'after 1.000001 milliseconds' => [2_147_483_001, 1_000_000, 4998],
    'after 2.5 seconds' => [2_147_483_003, 499_999_999, 2500],
    '1 nanosecond before the deadline' => [2_147_483_005, 999_999_998, 0],
    'at the deadline' => [2_147_483_005, 999_999_999, 0],
    'after the deadline' => [2_147_483_006, 500_000_000, 0],
    'long after the deadline' => [2_147_483_600, 0, 0],
]);

it('computes the time that remains across a change of second', function (int $seconds, int $nanoseconds, int $milliseconds, int $remaining): void {
    expect(Deadline::from([3, $nanoseconds], $milliseconds)->remainingAt([$seconds, 998_000_000]))->toBe($remaining);
})->with([
    'a deadline in the same second' => [3, 0, 999, 1],
    'a deadline in the next second' => [4, 0, 1999, 1],
    'a deadline with more than 1 second of nanoseconds' => [4, 999_000_000, 1001, 2],
    'a clock 1 nanosecond after a whole millisecond' => [4, 997_999_999, 2000, 999],
    'a clock 1 millisecond after a whole millisecond' => [4, 997_000_000, 2000, 999],
    'a clock on a whole millisecond' => [4, 998_000_000, 2000, 1000],
    'no time' => [3, 998_000_000, 0, 0],
    'a negative time' => [3, 999_000_000, -1500, 0],
]);
