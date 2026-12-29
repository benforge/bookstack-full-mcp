<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

/**
 * A mutant that a test killed: the failed test of its Pest process.
 */
final readonly class Kill
{
    /**
     * @param string $file The mutated source file, relative to the repository.
     * @param ?string $test The killing test as "<class>::<name>", or null when
     *                      its log gives no class or no name to select it.
     */
    public function __construct(
        public int $slot,
        public string $file,
        public ?string $test,
    ) {
    }

    /**
     * The pattern for --filter that selects the test and no other.
     */
    public function filter(): string
    {
        return '^' . preg_quote((string) $this->test) . '$';
    }
}
