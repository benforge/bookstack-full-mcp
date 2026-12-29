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
    public function __construct(private string $directory)
    {
    }

    /**
     * @return list<string>
     */
    public function problems(string $batch, int $untested, int $tested): array
    {
        try {
            $records = $this->read();
        } catch (UnexpectedValueException $unreadable) {
            return [sprintf(
                'Batch %s: the mutation record %s is unreadable.',
                $batch,
                $unreadable->getMessage(),
            )];
        }

        $counts = $this->countProblems($batch, $records, $untested, $tested);
        if ($counts !== []) {
            return $counts;
        }

        return $this->unattributed($batch, $records);
    }

    /**
     * @param list<Record> $records
     *
     * @return list<string>
     */
    private function countProblems(
        string $batch,
        array $records,
        int $untested,
        int $tested,
    ): array {
        $escaped = count(array_filter(
            $records,
            static fn (Record $record): bool => $record->status === 0,
        ));
        $problems = [];
        foreach ([
            ['untested', $untested, $escaped, 'code 0'],
            ['tested', $tested, count($records) - $escaped, 'a non-zero code'],
        ] as [$kind, $expected, $found, $code]) {
            if ($expected !== $found) {
                $problems[] = sprintf(
                    'Batch %s: the report counts %d %s mutants, but %d '
                    . 'processes exited with %s.',
                    $batch,
                    $expected,
                    $kind,
                    $found,
                    $code,
                );
            }
        }

        return $problems;
    }

    /**
     * The processes that exited with a code and have no failed test, and the
     * processes that a test bench error killed. A bench error gets one message
     * for each origin, with the number of mutants that it killed.
     *
     * @param list<Record> $records
     *
     * @return list<string>
     */
    private function unattributed(string $batch, array $records): array
    {
        $problems = [];
        $bench = [];
        foreach ($records as $record) {
            $failure = $record->failure();
            if ($failure?->type === BenchError::class) {
                $bench[$failure->origin][] = $failure;
            } elseif ($record->status !== 0 && $failure === null) {
                $problems[] = $this->withoutFailedTest($batch, $record);
            }
        }

        return [
            ...array_values(array_unique($problems)),
            ...array_values(array_map(
                fn (array $failures): string => $this->benchMessage(
                    $batch,
                    $failures,
                ),
                $bench,
            )),
        ];
    }

    private function withoutFailedTest(string $batch, Record $record): string
    {
        return sprintf(
            'Batch %s: the mutant of %s exited with code %d in slot %s and %s',
            $batch,
            $this->relative($record->file),
            $record->status,
            $record->slot,
            $record->journal === null
                ? 'has no JUnit log.'
                : 'has a JUnit log with no failed test.',
        );
    }

    /**
     * @param non-empty-list<Failure> $failures
     */
    private function benchMessage(string $batch, array $failures): string
    {
        return sprintf(
            'Batch %s: %d %s killed by a test bench error, not by a test. '
            . 'The first of them failed test %s with %s at %s.',
            $batch,
            count($failures),
            count($failures) === 1 ? 'mutant was' : 'mutants were',
            $failures[0]->test,
            $failures[0]->type,
            $failures[0]->origin,
        );
    }

    private function relative(string $file): string
    {
        $root = dirname(__DIR__, 2) . '/';

        return str_starts_with($file, $root)
            ? substr($file, strlen($root))
            : $file;
    }

    /**
     * @return list<Record>
     *
     * @throws UnexpectedValueException With the file name of the first record that is not readable.
     */
    public function read(): array
    {
        [$records, $unreadable] = $this->readEach();
        if ($unreadable !== []) {
            throw new UnexpectedValueException($unreadable[0]);
        }

        return $records;
    }

    /**
     * Read each record that is readable and name the others.
     *
     * @return array{list<Record>, list<string>} The records, and the file names of the records that are not readable.
     */
    public function readEach(): array
    {
        $paths = glob($this->directory . '/*.record');
        $records = [];
        $unreadable = [];
        foreach ($paths === false ? [] : $paths as $path) {
            $content = (string) file_get_contents($path);
            if (preg_match('/^(\d+)\t([^\t\n]+)\t(\d+)\n$/', $content, $fields) !== 1) {
                $unreadable[] = basename($path);

                continue;
            }

            $journal = substr($path, 0, -strlen('.record')) . '.xml';
            $records[] = new Record(
                basename($path, '.record'),
                (int) $fields[1],
                $fields[2],
                $fields[3],
                is_file($journal) ? (string) file_get_contents($journal) : null,
            );
        }

        return [$records, $unreadable];
    }
}
