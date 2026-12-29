<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

use DOMDocument;
use DOMElement;

/**
 * Each batch has its own list of test files. A directory would add future
 * tests to every batch that uses it.
 */
final class Suites
{
    /**
     * @param list<Batch> $batches
     *
     * @return list<string>
     */
    public static function problems(string $root, array $batches): array
    {
        $config = new DOMDocument();
        if (! $config->load("{$root}/phpunit.mutation.xml")) {
            return ['Cannot read phpunit.mutation.xml.'];
        }

        $names = array_column($batches, 'name');
        $suites = [];
        $problems = [];
        foreach ($config->getElementsByTagName('testsuite') as $suite) {
            $name = $suite->getAttribute('name');
            $suites[] = $name;
            if (! in_array($name, $names, true)) {
                $problems[] = "Test suite {$name} has no mutation batch.";
            }

            if ($suite->childElementCount === 0) {
                $problems[] = "Test suite {$name} lists no file.";
            } elseif (! self::listsOnlyFiles($suite)) {
                $problems[] = "Test suite {$name} must list only files.";
            }
        }

        return [...$problems, ...self::missingOrRepeated($names, $suites)];
    }

    private static function listsOnlyFiles(DOMElement $suite): bool
    {
        foreach ($suite->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName !== 'file') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $names
     * @param list<string> $suites
     *
     * @return list<string>
     */
    private static function missingOrRepeated(array $names, array $suites): array
    {
        $counts = array_count_values($suites);
        $problems = [];
        foreach ($names as $name) {
            if (! isset($counts[$name])) {
                $problems[] = "Batch {$name} has no test suite.";
            } elseif ($counts[$name] > 1) {
                $problems[] = "Batch {$name} has more than one test suite.";
            }
        }

        return $problems;
    }
}
