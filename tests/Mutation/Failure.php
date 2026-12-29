<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

use DOMDocument;
use DOMElement;
use DOMXPath;
use ErrorException;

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
    ) {
    }

    public static function first(string $journal): ?self
    {
        $document = self::document($journal);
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
            )
            : null;
    }

    /**
     * A log that is not XML, for example the output of a PHP fatal error, has
     * no failed test.
     */
    private static function document(string $journal): ?DOMDocument
    {
        $document = new DOMDocument();
        set_error_handler(static function (int $level, string $message): never {
            throw new ErrorException($message, 0, $level);
        });

        try {
            return $journal !== '' && $document->loadXML($journal)
                ? $document
                : null;
        } catch (ErrorException) {
            return null;
        } finally {
            restore_error_handler();
        }
    }

    private static function test(DOMElement $failure): string
    {
        $parent = $failure->parentNode;
        foreach (['file', 'name'] as $name) {
            $attribute = $parent instanceof DOMElement
                ? $parent->getAttribute($name)
                : '';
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
