<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

use SimpleXMLElement;

/**
 * The first failed test of a JUnit log that Pest wrote: the test, the class of
 * its exception and the place where the exception was thrown.
 *
 * Pest writes the text of a failure as the name of the test, "<class>:
 * <message>" and one "at <file>:<line>" line for each frame. The place of the
 * throw is the first of these lines.
 */
final readonly class Failure
{
    public function __construct(
        public string $test,
        public string $type,
        public string $origin,
    ) {}

    public static function first(string $journal): ?self
    {
        $previous = libxml_use_internal_errors(true);
        $document = simplexml_load_string($journal);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $failures = $document === false ? null : $document->xpath('//failure | //error');
        $failure = is_array($failures) ? ($failures[0] ?? null) : null;

        return $failure === null ? null : new self(self::test($failure), (string) $failure['type'], self::origin((string) $failure));
    }

    private static function test(SimpleXMLElement $failure): string
    {
        $parents = $failure->xpath('..');
        $parent = is_array($parents) ? ($parents[0] ?? null) : null;
        foreach (['file', 'name'] as $attribute) {
            if ($parent !== null && (string) $parent[$attribute] !== '') {
                return (string) $parent[$attribute];
            }
        }

        return 'an unknown test';
    }

    private static function origin(string $text): string
    {
        $origin = 'an unknown location';
        foreach (array_reverse(explode("\n", $text)) as $line) {
            if (preg_match('/^at (.+:\d+)$/', rtrim($line, "\r"), $match) !== 1) {
                break;
            }

            $origin = $match[1];
        }

        return $origin;
    }
}
