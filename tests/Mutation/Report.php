<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

/**
 * The report that Pest prints for one mutation batch.
 *
 * Reject timeouts before comparing scores. Pest counts them as killed mutants.
 */
final readonly class Report
{
    public function __construct(private string $log) {}

    /**
     * @return list<string>
     */
    public function problems(string $batch, int $processes, float $minimum): array
    {
        $mutations = $this->line('Mutations: .*');
        if ($mutations === null || $this->line('Score: .*') === null || $this->line("Parallel:  $processes processes") === null) {
            return ["The mutation report of batch $batch is missing."];
        }

        if (preg_match('/\b(\d+) timeout\b/', $mutations, $match) === 1) {
            return ["Mutants that timed out in batch $batch: $match[1]."];
        }

        $score = $this->score($mutations);
        if ($score === null) {
            return ["Invalid mutation counts for batch $batch."];
        }

        return match (true) {
            $score > $minimum => [sprintf('Batch %s scored %.2f%%. Raise min from %.2f to %.2f in tests/Mutation/batches.json.', $batch, $score, $minimum, $score)],
            $score < $minimum => [sprintf('Batch %s scored %.2f%% below the minimum of %.2f%%.', $batch, $score, $minimum)],
            default => [],
        };
    }

    private function score(string $mutations): ?float
    {
        if (preg_match('/^  Mutations: (?:(\d+) untested, )?(?:(\d+) uncovered, )?(\d+) tested$/', $mutations, $counts) !== 1) {
            return null;
        }

        $tested = (int) $counts[3];
        $total = (int) $counts[1] + (int) $counts[2] + $tested;

        // Pest rounds the displayed percentage. Truncate the ratio in hundredths instead.
        return $total === 0 ? null : intdiv($tested * 10_000, $total) / 100;
    }

    private function line(string $pattern): ?string
    {
        return preg_match("/^  $pattern$/m", $this->log, $match) === 1 ? $match[0] : null;
    }
}
