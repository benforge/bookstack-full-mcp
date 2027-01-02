<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

use UnexpectedValueException;

/**
 * The report that Pest prints for one mutation batch.
 *
 * Reject timeouts before comparing scores. Pest counts them as killed mutants.
 * It counts as killed each mutant process that exits with a code other than 0,
 * so check the records of the processes too: see Records.
 *
 * When the report is accepted, it also saves the killed mutants that its counts
 * rely on as the plan of the control run, from the same records: see Control.
 */
final readonly class Report
{
    /**
     * @param string $records The folder with the records of the mutant processes of the batch.
     * @param ?string $root The repository, to give the mutated files relative to it. The default is the repository of this class.
     */
    public function __construct(private string $log, private string $records, private ?string $root = null)
    {
    }

    /**
     * @return list<string>
     */
    public function problems(string $batch, int $processes, float $minimum): array
    {
        $mutations = $this->line('Mutations: .*');
        if ($mutations === null || $this->line('Score: .*') === null || $this->line("Parallel:  {$processes} processes") === null) {
            return ["The mutation report of batch {$batch} is missing."];
        }

        if (preg_match('/\b(\d+) timeout\b/', $mutations, $match) === 1) {
            return ["Mutants that timed out in batch {$batch}: {$match[1]}."];
        }

        $counts = $this->counts($mutations);

        return $counts === null ? ["Invalid mutation counts for batch {$batch}."] : $this->countedProblems($batch, $counts, $minimum);
    }

    /**
     * @param array{untested: int, uncovered: int, tested: int} $counts
     *
     * @return list<string>
     */
    private function countedProblems(string $batch, array $counts, float $minimum): array
    {
        $reader = new Records($this->records);
        try {
            $records = $reader->read();
        } catch (UnexpectedValueException $unreadable) {
            return [sprintf('Batch %s: the mutation record %s is unreadable.', $batch, $unreadable->getMessage())];
        }

        $recorded = $reader->problems($batch, $records, $counts['untested'], $counts['tested']);
        $score = $this->score($counts);

        return match (true) {
            $recorded !== [] => $recorded,
            $score === null => ["Invalid mutation counts for batch {$batch}."],
            $score > $minimum => [sprintf('Batch %s scored %.2f%%. Raise min from %.2f to %.2f in tests/Mutation/batches.json.', $batch, $score, $minimum, $score)],
            $score < $minimum => [sprintf('Batch %s scored %.2f%% below the minimum of %.2f%%.', $batch, $score, $minimum)],
            default => $this->plan($records),
        };
    }

    /**
     * @param list<Record> $records
     *
     * @return list<string>
     */
    private function plan(array $records): array
    {
        (new Control($this->records, $this->root ?? dirname(__DIR__, 2)))->save($records);

        return [];
    }

    /**
     * @return ?array{untested: int, uncovered: int, tested: int}
     */
    private function counts(string $mutations): ?array
    {
        if (preg_match('/^  Mutations: (?:(\d+) untested, )?(?:(\d+) uncovered, )?(\d+) tested$/', $mutations, $counts) !== 1) {
            return null;
        }

        return ['untested' => (int) $counts[1], 'uncovered' => (int) $counts[2], 'tested' => (int) $counts[3]];
    }

    /**
     * @param array{untested: int, uncovered: int, tested: int} $counts
     */
    private function score(array $counts): ?float
    {
        $total = $counts['untested'] + $counts['uncovered'] + $counts['tested'];

        // Pest rounds the displayed percentage. Truncate the ratio in hundredths instead.
        return $total === 0 ? null : intdiv($counts['tested'] * 10_000, $total) / 100;
    }

    /** @return array{int, int} */
    public function badgeCounts(): array
    {
        $counts = $this->counts($this->line('Mutations: .*') ?? '');
        if ($counts === null) {
            throw new UnexpectedValueException('Missing mutation counts.');
        }

        return [$counts['tested'], array_sum($counts)];
    }

    private function line(string $pattern): ?string
    {
        return preg_match("/^  {$pattern}$/m", $this->log, $match) === 1 ? $match[0] : null;
    }
}
