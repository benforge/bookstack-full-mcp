<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * A point in time on the monotonic clock of the system, after which a step
 * of the module must stop. The clock does not change with the time of day.
 *
 * The module reads the clock as whole seconds and nanoseconds (hrtime()),
 * which are integers on each platform: hrtime(true) gives a float on a
 * 32-bit PHP. Each value in the calculations stays below 2^31 for a
 * deadline of less than 2 000 000 s.
 */
final readonly class Deadline
{
    /**
     * @param int $nanoseconds from -999 000 000 to 1 998 999 999, added to the seconds
     */
    private function __construct(private int $seconds, private int $nanoseconds) {}

    public static function in(int $milliseconds): self
    {
        return self::from(hrtime(), $milliseconds);
    }

    /**
     * The deadline at this time after a value of the clock.
     *
     * @param array{int, int} $clock the seconds and nanoseconds of the clock (hrtime())
     */
    public static function from(array $clock, int $milliseconds): self
    {
        return new self($clock[0] + intdiv($milliseconds, 1000), $clock[1] + $milliseconds % 1000 * 1_000_000);
    }

    /**
     * The whole milliseconds that remain, or 0 after the deadline.
     */
    public function remaining(): int
    {
        return $this->remainingAt(hrtime());
    }

    /**
     * The whole milliseconds that remain at a value of the clock, or 0 after
     * the deadline.
     *
     * @param array{int, int} $clock the seconds and nanoseconds of the clock (hrtime())
     */
    public function remainingAt(array $clock): int
    {
        $nanoseconds = $this->nanoseconds - $clock[1];
        // intdiv() rounds toward zero: a negative part rounds down here.
        $milliseconds = intdiv($nanoseconds, 1_000_000) - ($nanoseconds % 1_000_000 < 0 ? 1 : 0);

        return max(0, ($this->seconds - $clock[0]) * 1000 + $milliseconds);
    }
}
