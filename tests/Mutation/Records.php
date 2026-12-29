<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

use BookStackFullMcp\Tests\Http\Support\BenchError;
use UnexpectedValueException;

/**
 * The records of the mutant processes of one batch.
 *
 * pest-plugin-mutate 5.0.2 counts as killed each mutant process that exits
 * with a code other than 0, also when it fails before a test runs. These
 * records show how each process ended. Each record is a file "<id>.record" in
 * the folder of the batch. It holds the exit code, the mutated file and the
 * TEST_TOKEN of the process, separated by tabs. The JUnit log of the process is
 * next to it, as "<id>.xml".
 */
final readonly class Records
{
    public function __construct(private string $directory) {}

    /**
     * @return list<string>
     */
    public function problems(string $batch, int $untested, int $tested): array
    {
        try {
            $records = $this->read();
        } catch (UnexpectedValueException $unreadable) {
            return ["Batch $batch: the mutation record {$unreadable->getMessage()} is unreadable."];
        }

        $escaped = count(array_filter($records, static fn (Record $record): bool => $record->status === 0));
        $counts = $this->countProblems($batch, $untested, $tested, $escaped, count($records) - $escaped);
        if ($counts !== []) {
            return $counts;
        }

        $problems = [];
        foreach ($records as $record) {
            $problem = $this->problem($batch, $record);
            if ($problem !== null) {
                $problems[$problem] = $problem;
            }
        }

        return array_values($problems);
    }

    /**
     * @return list<string>
     */
    private function countProblems(string $batch, int $untested, int $tested, int $escaped, int $killed): array
    {
        $problems = [];
        if ($escaped !== $untested) {
            $problems[] = sprintf('Batch %s: the report counts %d untested mutants, but %d mutant processes exited with code 0.', $batch, $untested, $escaped);
        }

        if ($killed !== $tested) {
            $problems[] = sprintf('Batch %s: the report counts %d tested mutants, but %d mutant processes exited with a non-zero code.', $batch, $tested, $killed);
        }

        return $problems;
    }

    private function problem(string $batch, Record $record): ?string
    {
        if ($record->status === 0) {
            return null;
        }

        $mutant = sprintf('Batch %s: the mutant of %s', $batch, $this->relative($record->file));
        $ended = sprintf('exited with code %d in slot %s and', $record->status, $record->slot);
        if ($record->journal === null) {
            return "$mutant $ended has no JUnit log.";
        }

        $failure = Failure::first($record->journal);
        if ($failure === null) {
            return "$mutant $ended has a JUnit log with no failed test.";
        }

        return $failure->type === BenchError::class
            ? sprintf('%s was killed by a test bench error in slot %s, not by a test. Test %s failed with %s at %s.', $mutant, $record->slot, $failure->test, $failure->type, $failure->origin)
            : null;
    }

    private function relative(string $file): string
    {
        $root = dirname(__DIR__, 2) . '/';

        return str_starts_with($file, $root) ? substr($file, strlen($root)) : $file;
    }

    /**
     * @return list<Record>
     */
    private function read(): array
    {
        $paths = glob($this->directory . '/*.record');
        $records = [];
        foreach ($paths === false ? [] : $paths as $path) {
            $content = (string) file_get_contents($path);
            if (preg_match('/^(\d+)\t([^\t\n]+)\t(\d+)\n$/', $content, $fields) !== 1) {
                throw new UnexpectedValueException(basename($path));
            }

            $journal = substr($path, 0, -strlen('.record')) . '.xml';
            $records[] = new Record((int) $fields[1], $fields[2], $fields[3], is_file($journal) ? (string) file_get_contents($journal) : null);
        }

        return $records;
    }
}
