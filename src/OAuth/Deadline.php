<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * A point in time on the monotonic clock of the system, after which a step
 * of the module must stop. The clock does not change with the time of day.
 */
final readonly class Deadline
{
    private function __construct(private int $end) {}

    public static function in(int $milliseconds): self
    {
        return new self(hrtime(true) + $milliseconds * 1_000_000);
    }

    /**
     * The whole milliseconds that remain, or 0 after the deadline.
     */
    public function remaining(): int
    {
        return max(0, intdiv($this->end - hrtime(true), 1_000_000));
    }
}
