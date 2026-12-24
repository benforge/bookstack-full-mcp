<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Doubles;

/**
 * Stands in for the function that applies a read timeout to the response
 * stream. It records each timeout and the time of the call.
 */
final class TimeoutRecorder
{
    /**
     * @var list<array{seconds: float, at: float}>
     */
    public array $timeouts = [];

    public function __construct(private readonly bool $applies = true) {}

    public function __invoke(float $seconds): bool
    {
        $this->timeouts[] = ['seconds' => $seconds, 'at' => microtime(true)];

        return $this->applies;
    }
}
