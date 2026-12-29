<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

/**
 * What scripts/coverage-php.sh recorded for the Pest process of one mutant.
 */
final readonly class Record
{
    /**
     * @param string $id The name of the record file, without its extension: it tells the mutants apart.
     * @param string $file The mutated source file, as an absolute path.
     * @param string $slot The TEST_TOKEN of the process: its HTTP worker.
     * @param ?string $journal The JUnit log of the process, if it wrote one.
     */
    public function __construct(
        public string $id,
        public int $status,
        public string $file,
        public string $slot,
        public ?string $journal,
    ) {
    }
}
