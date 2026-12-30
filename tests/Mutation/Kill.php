<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

/**
 * A mutant that a test killed: the failed test of its Pest process.
 */
final readonly class Kill
{
    /**
     * @param string $id The record of the mutant process: it tells the mutants of one file apart.
     * @param int $status The exit code of the mutant process.
     * @param string $file The mutated source file, relative to the repository.
     * @param ?string $test The killing test as "<class>::<name>", or null when
     *                      its log gives no class or no name to select it.
     */
    public function __construct(
        public int $slot,
        public string $id,
        public int $status,
        public string $file,
        public ?string $test,
    ) {
    }

    /**
     * What a record shows now: the slot, the exit code, the mutated file, and
     * the failed test, if the JUnit log gives one with a class and a name.
     *
     * @param string $root The repository, to give the mutated file relative to it.
     */
    public static function observed(Record $record, string $root): self
    {
        $failure = $record->failure();
        $prefix = rtrim($root, '/') . '/';

        return new self(
            (int) $record->slot,
            $record->id,
            $record->status,
            str_starts_with($record->file, $prefix) ? substr($record->file, strlen($prefix)) : $record->file,
            $failure === null || $failure->class === '' || $failure->name === ''
                ? null
                : "{$failure->class}::{$failure->name}",
        );
    }

    /**
     * The reference of the mutant in a diagnostic: its file and its record.
     */
    public function ref(): string
    {
        return "{$this->file} (record {$this->id})";
    }

    /**
     * What differs from the planned kill, by field.
     *
     * @return array<string, string>
     */
    public function changes(self $planned): array
    {
        $changes = [];
        foreach ([
            'slot' => ['slot', $planned->slot, $this->slot],
            'status' => ['exit code', $planned->status, $this->status],
            'file' => ['mutated file', $planned->file, $this->file],
            'test' => ['failed test', $planned->test ?? 'none', $this->test ?? 'none'],
        ] as $field => [$label, $before, $now]) {
            if ($before !== $now) {
                $changes[$field] = "{$label} {$before}, now {$now}";
            }
        }

        return $changes;
    }

    /**
     * The pattern for --filter that selects the test and no other.
     */
    public function filter(): string
    {
        return '^' . preg_quote((string) $this->test, '/') . '$';
    }
}
