<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

/**
 * The report that Pest prints for one mutation batch.
 *
 * The plugin gives the exit code of the minimum score. This class finds the
 * other problems of the report. The plugin counts a timed-out mutant as
 * killed in the score, so a timeout is a problem too.
 */
final readonly class Report
{
    public function __construct(private string $log) {}

    /**
     * @return list<string>
     */
    public function problems(string $batch, int $processes): array
    {
        if (! $this->isComplete($processes)) {
            return ["The mutation report of batch $batch is missing."];
        }

        $timeouts = preg_match('/\b(\d+) timeout\b/', (string) $this->line('Mutations: .*'), $match) === 1
            ? (int) $match[1]
            : 0;

        return $timeouts === 0 ? [] : ["Mutants that timed out in batch $batch: $timeouts."];
    }

    private function isComplete(int $processes): bool
    {
        return $this->line('Mutations: .*') !== null
            && $this->line('Score: .*') !== null
            && $this->line("Parallel:  $processes processes") !== null;
    }

    private function line(string $pattern): ?string
    {
        return preg_match("/^  $pattern$/m", $this->log, $match) === 1 ? $match[0] : null;
    }
}
