<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

use DOMElement;
use DOMXPath;

/**
 * The first failed test of a JUnit log that Pest wrote: the test, the class of
 * its exception and the place where the exception was thrown. An error that
 * belongs to a test suite, not to a test, is not a failed test.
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
        public string $class,
        public string $name,
    ) {
    }

    public static function first(string $journal): ?self
    {
        $document = Journal::document($journal);
        if ($document === null) {
            return null;
        }

        $failures = (new DOMXPath($document))->query('//testcase/failure | //testcase/error');
        $failure = $failures === false ? null : $failures->item(0);

        return $failure instanceof DOMElement
            ? new self(
                self::test($failure),
                $failure->getAttribute('type'),
                self::origin($failure->textContent),
                self::attribute($failure, 'class'),
                self::attribute($failure, 'name'),
            )
            : null;
    }

    private static function attribute(DOMElement $failure, string $name): string
    {
        $parent = $failure->parentNode;

        return $parent instanceof DOMElement ? $parent->getAttribute($name) : '';
    }

    private static function test(DOMElement $failure): string
    {
        foreach (['file', 'name'] as $name) {
            $attribute = self::attribute($failure, $name);
            if ($attribute !== '') {
                return $attribute;
            }
        }

        return 'an unknown test';
    }

    private static function origin(string $text): string
    {
        $origin = 'an unknown location';
        foreach (array_reverse(explode("\n", $text)) as $line) {
            $at = preg_match('/^at (.+:\d+)$/', rtrim($line, "\r"), $match);
            if ($at !== 1) {
                break;
            }

            $origin = $match[1];
        }

        return $origin;
    }
}
