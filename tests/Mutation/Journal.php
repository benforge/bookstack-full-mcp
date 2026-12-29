<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

use DOMDocument;
use DOMElement;
use DOMXPath;
use ErrorException;

/**
 * A JUnit log that Pest wrote.
 */
final readonly class Journal
{
    /**
     * A log that is not XML, for example the output of a PHP fatal error, has
     * no document.
     */
    public static function document(string $journal): ?DOMDocument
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

    /**
     * How each test of the log ended, by "<class>::<name>": passed, failed
     * (a failure or an error) or skipped. A test that appears more than once,
     * for example with a data set, gets its worst outcome.
     *
     * @return ?array<string, string> Null when the log is not readable.
     */
    public static function outcomes(string $journal): ?array
    {
        $document = self::document($journal);
        if ($document === null) {
            return null;
        }

        $outcomes = [];
        $cases = (new DOMXPath($document))->query('//testcase');
        foreach ($cases === false ? [] : $cases as $case) {
            if ($case instanceof DOMElement) {
                $key = $case->getAttribute('class') . '::' . $case->getAttribute('name');
                $outcomes[$key] = self::worst($outcomes[$key] ?? 'passed', self::outcome($case));
            }
        }

        return $outcomes;
    }

    private static function outcome(DOMElement $case): string
    {
        foreach ($case->childNodes as $child) {
            if (in_array($child->nodeName, ['failure', 'error'], true)) {
                return 'failed';
            }

            if ($child->nodeName === 'skipped') {
                return 'skipped';
            }
        }

        return 'passed';
    }

    private static function worst(string $first, string $second): string
    {
        foreach (['failed', 'skipped'] as $outcome) {
            if ($first === $outcome || $second === $outcome) {
                return $outcome;
            }
        }

        return 'passed';
    }
}
