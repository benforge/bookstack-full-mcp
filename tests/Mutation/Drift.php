<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

/**
 * What the records give now, compared with the kills of the plan, in both
 * directions: a planned kill whose evidence is gone or changed, and a killed
 * mutant that the plan does not have. A failed process, or something else, can
 * change the records after the report check.
 */
final readonly class Drift
{
    public function __construct(private string $records, private string $root)
    {
    }

    /**
     * @param list<Kill> $planned
     *
     * @return list<string>
     */
    public function problems(string $batch, array $planned): array
    {
        [$records, $unreadable] = (new Records($this->records))->readEach();
        $current = [];
        foreach ($records as $record) {
            $current[$record->id] = $record;
        }

        $problems = [];
        foreach ($planned as $kill) {
            $problem = $this->changed($batch, $kill, $current[$kill->id] ?? null);
            if ($problem !== null) {
                $problems[] = $problem;
            }

            unset($current[$kill->id]);
        }

        $ids = array_map(static fn (Kill $kill): string => "{$kill->id}.record", $planned);
        foreach (array_diff($unreadable, $ids) as $name) {
            $problems[] = sprintf('Batch %s: the mutation record %s is unreadable and is not in the plan of the control run.', $batch, $name);
        }

        return [...$problems, ...$this->added($batch, $current)];
    }

    /**
     * @param array<string, Record> $current The records that the plan does not give.
     *
     * @return list<string>
     */
    private function added(string $batch, array $current): array
    {
        $problems = [];
        foreach ($current as $record) {
            if ($record->status !== 0) {
                $kill = Kill::observed($record, $this->root);
                $problems[] = sprintf(
                    'Batch %s: the mutant %s in slot %d is not in the plan of the control run, so its killing test was not checked.',
                    $batch,
                    $kill->ref(),
                    $kill->slot,
                );
            }
        }

        return $problems;
    }

    private function changed(string $batch, Kill $planned, ?Record $record): ?string
    {
        if ($record === null || ($record->status !== 0 && ($record->journal === null || Journal::document($record->journal) === null))) {
            return sprintf(
                'Batch %s: the record or the JUnit log of the mutant %s in slot %d is missing or unreadable since the plan of the control run, so its killing test cannot be checked.',
                $batch,
                $planned->ref(),
                $planned->slot,
            );
        }

        $changes = Kill::observed($record, $this->root)->changes($planned);
        if ($record->status === 0) {
            unset($changes['test']);
        } elseif ($record->failure() === null) {
            $changes['test'] = 'its JUnit log has no failed test';
        }

        return $changes === [] ? null : sprintf(
            'Batch %s: the record or the JUnit log of the mutant %s in slot %d changed since the plan of the control run (%s), so its killing test cannot be trusted.',
            $batch,
            $planned->ref(),
            $planned->slot,
            implode('; ', $changes),
        );
    }
}
