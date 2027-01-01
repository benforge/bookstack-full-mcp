<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

/**
 * A part of the mutation tests: the source files that it mutates, the test
 * suite with the same name, the route cache mode of its BookStack host and the
 * minimum score that it must reach.
 */
final readonly class Batch
{
    /**
     * @param list<string> $files Paths from the repository root.
     */
    public function __construct(
        public string $name,
        public string $domain,
        public int $mode,
        public float $min,
        public array $files,
    ) {
    }
}
