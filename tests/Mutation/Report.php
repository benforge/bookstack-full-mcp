<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

/**
 * The report that Pest prints for one mutation batch.
 *
 * The plugin gives the exit code of the minimum score. This class finds the
 * other problems of the report.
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

        return [];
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
