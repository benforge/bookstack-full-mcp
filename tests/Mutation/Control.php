<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

use UnexpectedValueException;

/**
 * The control run of one mutation batch.
 *
 * A test can fail on a mutant for a reason of its slot, not of the mutant: a
 * slot that is badly installed, an order dependence in the filtered tests, or
 * a state that an earlier mutant left. The batch runs again, on the original
 * code and in the slot of the mutant, each test that killed a mutant. The
 * report check saves these kills in a plan (see Plan). This class reads the
 * result of the runs against this plan.
 *
 * scripts/check-mutation.sh writes the result of the run of slot N in the
 * folder of the records of the batch: "control-N.xml", the JUnit log, and
 * "control-N.status", the exit code. The control fails closed: a missing or
 * unreadable file refuses the batch.
 */
final readonly class Control
{
    /**
     * @param string $records The folder with the records of the mutant processes of the batch.
     * @param string $root The repository, to give the mutated files relative to it.
     */
    public function __construct(private string $records, private string $root)
    {
    }

    /**
     * Save the kills that the control run must check, from the records that the
     * report check accepted. Refuse a batch whose records no longer give the
     * killed mutants that the report counts.
     *
     * @param int $tested The number of killed mutants that the report counts.
     *
     * @return list<string> The problems of the batch.
     */
    public function save(string $batch, int $tested): array
    {
        try {
            $kills = $this->kills();
        } catch (UnexpectedValueException $unreadable) {
            return [sprintf('Batch %s: the mutation record %s is unreadable.', $batch, $unreadable->getMessage())];
        }

        if (count($kills) !== $tested) {
            return [sprintf('Batch %s: the report counts %d killed mutants, but the records give %d killing tests.', $batch, $tested, count($kills))];
        }

        (new Plan($kills))->save($this->records);

        return [];
    }

    /**
     * @param string $digest The digest of the plan that the report check saved, from the process that started the control run.
     *
     * @return list<string>
     */
    public function problems(string $batch, string $digest): array
    {
        $plan = Plan::load($this->records);
        if ($plan === null) {
            return [sprintf('Batch %s: the plan of the control run is missing or unreadable (%s).', $batch, Plan::FILE)];
        }

        if (Plan::digest($this->records) !== $digest) {
            return [sprintf('Batch %s: the plan of the control run changed since the report check saved it (%s).', $batch, Plan::FILE)];
        }

        $problems = $this->lost($batch, $plan->kills);
        $named = [];
        foreach ($plan->kills as $kill) {
            if ($kill->test === null) {
                $problems[] = sprintf(
                    'Batch %s: the failed test of the mutant %s in slot %d has no class or name, so the control run cannot select it.',
                    $batch,
                    $kill->ref(),
                    $kill->slot,
                );
            } else {
                $named[$kill->slot][$kill->test][$kill->ref()] = $kill->ref();
            }
        }

        ksort($named);
        foreach ($named as $slot => $tests) {
            $problems = [...$problems, ...$this->slotProblems($batch, $slot, $tests)];
        }

        return [...$problems, ...$this->unplanned($batch, $plan)];
    }

    /**
     * The control runs that left files for a slot that the plan does not give.
     *
     * @return list<string>
     */
    private function unplanned(string $batch, Plan $plan): array
    {
        $planned = array_map(static fn (Kill $kill): int => $kill->slot, $plan->kills);
        $slots = [];
        foreach (glob("{$this->records}/control-*") ?: [] as $path) {
            if (preg_match('/^control-(\d+)\.(?:xml|status)$/D', basename($path), $match) === 1 && ! in_array((int) $match[1], $planned, true)) {
                $slots[(int) $match[1]] = (int) $match[1];
            }
        }

        ksort($slots);

        return array_values(array_map(
            static fn (int $slot): string => sprintf('Batch %s: the control run of slot %d left files, but the plan has no test for this slot.', $batch, $slot),
            $slots,
        ));
    }

    /**
     * The kills of the plan that the records no longer give, and the kills that
     * the records give and the plan does not: the process of the control run, or
     * something else, changed or removed the evidence of the plan.
     *
     * @param list<Kill> $planned
     *
     * @return list<string>
     */
    private function lost(string $batch, array $planned): array
    {
        $current = [];
        foreach ($this->kills() as $kill) {
            $current[$kill->id] = $kill;
        }

        $problems = [];
        foreach ($planned as $kill) {
            if (! isset($current[$kill->id]) || ! $current[$kill->id]->same($kill)) {
                $problems[] = sprintf(
                    'Batch %s: the record or the JUnit log of the mutant %s in slot %d is missing or unreadable since the plan of the control run, so its killing test cannot be checked.',
                    $batch,
                    $kill->ref(),
                    $kill->slot,
                );
            }

            unset($current[$kill->id]);
        }

        foreach ($current as $kill) {
            $problems[] = sprintf(
                'Batch %s: the mutant %s in slot %d is not in the plan of the control run, so its killing test was not checked.',
                $batch,
                $kill->ref(),
                $kill->slot,
            );
        }

        return $problems;
    }

    /**
     * @param array<string, array<string, string>> $tests The references of the mutants that each test killed.
     *
     * @return list<string>
     */
    private function slotProblems(string $batch, int $slot, array $tests): array
    {
        $outcomes = $this->outcomes($slot);
        $code = $this->code($slot);
        $killed = $this->killed(array_merge(...array_values($tests)));
        if ($outcomes === null || $code === null) {
            return [sprintf(
                'Batch %s: the control run of slot %d has no %s, so it does not check the tests that killed %s.',
                $batch,
                $slot,
                $outcomes === null ? 'readable JUnit log' : 'exit code',
                $killed,
            )];
        }

        $problems = [];
        foreach ($tests as $test => $files) {
            $problem = $this->testProblem($batch, $slot, $test, $this->sorted($files), $outcomes[$test] ?? null);
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        return $problems === [] && $code !== 0
            ? [$this->exitProblem($batch, $slot, $code, $killed)]
            : $problems;
    }

    private function exitProblem(string $batch, int $slot, int $code, string $killed): string
    {
        return sprintf(
            'Batch %s: the control run of slot %d exited with code %d and has no failed test among the tests that killed %s.',
            $batch,
            $slot,
            $code,
            $killed,
        );
    }

    /**
     * @param array<string, string> $refs The references of mutants.
     */
    private function killed(array $refs): string
    {
        return sprintf('%d %s: %s', count($refs), count($refs) === 1 ? 'mutant' : 'mutants', implode(', ', $this->sorted($refs)));
    }

    /**
     * @param array<string, string> $refs
     *
     * @return list<string>
     */
    private function sorted(array $refs): array
    {
        ksort($refs);

        return array_values($refs);
    }

    /**
     * @param list<string> $files The references of the mutants that the test killed.
     */
    private function testProblem(string $batch, int $slot, string $test, array $files, ?string $outcome): ?string
    {
        $count = sprintf('%d %s', count($files), count($files) === 1 ? 'mutant' : 'mutants');
        $refs = implode(', ', $files);

        return match ($outcome) {
            'passed' => null,
            'failed' => sprintf('Batch %s: test %s killed %s in slot %d: %s, but it fails on the original code in slot %d.', $batch, $test, $count, $slot, $refs, $slot),
            default => sprintf('Batch %s: the control run of slot %d did not run test %s, which killed %s: %s.', $batch, $slot, $test, $count, $refs),
        };
    }

    /**
     * @return array<string, string>|null
     */
    private function outcomes(int $slot): ?array
    {
        $file = "{$this->records}/control-{$slot}.xml";

        return is_file($file) ? Journal::outcomes((string) file_get_contents($file)) : null;
    }

    private function code(int $slot): ?int
    {
        $file = "{$this->records}/control-{$slot}.status";
        $content = is_file($file) ? (string) file_get_contents($file) : '';

        return preg_match('/^(\d+)\n?$/D', $content, $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * @return list<Kill>
     */
    private function kills(): array
    {
        $kills = [];
        foreach ((new Records($this->records))->read() as $record) {
            $failure = $record->status === 0 || $record->journal === null
                ? null
                : Failure::first($record->journal);
            if ($failure !== null) {
                $kills[] = new Kill(
                    (int) $record->slot,
                    $record->id,
                    $this->relative($record->file),
                    $failure->class === '' || $failure->name === ''
                        ? null
                        : "{$failure->class}::{$failure->name}",
                );
            }
        }

        return $kills;
    }

    private function relative(string $file): string
    {
        $prefix = rtrim($this->root, '/') . '/';

        return str_starts_with($file, $prefix)
            ? substr($file, strlen($prefix))
            : $file;
    }
}
