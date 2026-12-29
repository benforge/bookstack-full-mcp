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
     * @param string $file The mutated source file, relative to the repository.
     * @param ?string $test The killing test as "<class>::<name>", or null when
     *                      its log gives no class or no name to select it.
     */
    public function __construct(
        public int $slot,
        public string $id,
        public string $file,
        public ?string $test,
    ) {
    }

    /**
     * The reference of the mutant in a diagnostic: its file and its record.
     */
    public function ref(): string
    {
        return "{$this->file} (record {$this->id})";
    }

    public function same(self $other): bool
    {
        return $this->slot === $other->slot && $this->id === $other->id
            && $this->file === $other->file && $this->test === $other->test;
    }

    /**
     * The pattern for --filter that selects the test and no other.
     */
    public function filter(): string
    {
        return '^' . preg_quote((string) $this->test) . '$';
    }
}
