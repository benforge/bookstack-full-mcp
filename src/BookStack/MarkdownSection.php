<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use DomainException;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\TaskList\TaskListExtension;
use League\CommonMark\Node\RawMarkupContainerInterface;
use League\CommonMark\Parser\MarkdownParser;

final class MarkdownSection
{
    private const string UNLOCATED = 'Cannot locate the Markdown heading safely.';

    public static function replace(PageOutline $outline, string $source, string $selector, string $text): string
    {
        $positions = self::positions($source, $outline);
        $section = $outline->section($selector, $positions, strlen($source));
        $newline = str_contains($source, "\r\n") ? "\r\n" : "\n";
        $space = $newline . $newline;
        $suffix = $section->end === strlen($source) ? '' : $space;

        return $section->replace($source, $space . $text . $suffix);
    }

    /** @return list<PageHeading> */
    private static function positions(string $source, PageOutline $outline): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $source, flags: PREG_SPLIT_OFFSET_CAPTURE);
        $positions = [];
        $document = self::parser()->parse($source);
        foreach ($document->children() as $node) {
            if ($node instanceof Heading) {
                $positions[] = self::position($node, $outline->headings[count($positions)] ?? null, $lines);
            }
        }

        if (count($positions) !== count($outline->headings)) {
            throw new DomainException('The Markdown headings differ from the outline.');
        }

        // Raw HTML can add one heading and hide another, even when both titles and levels match.
        foreach ($document->iterator() as $node) {
            if ($node instanceof RawMarkupContainerInterface) {
                throw new DomainException('Cannot replace a section in Markdown that contains raw HTML.');
            }
        }

        return $positions;
    }

    /** @param list<array{string, int<0, max>}>|false $lines */
    private static function position(Heading $node, ?PageHeading $heading, array|false $lines): PageHeading
    {
        if ($heading === null || $heading->level !== $node->getLevel()) {
            throw new DomainException('The Markdown headings differ from the outline.');
        }

        // CommonMark counts lines from one and splits them with the same expression. Keep the original bytes and line endings.
        [, $start] = $lines[($node->getStartLine() ?? 0) - 1] ?? throw new DomainException(self::UNLOCATED);
        [$text, $offset] = $lines[($node->getEndLine() ?? 0) - 1] ?? throw new DomainException(self::UNLOCATED);

        return new PageHeading($heading->id, $heading->title, $heading->level, $start, $offset + strlen($text));
    }

    private static function parser(): MarkdownParser
    {
        $environment = new Environment();
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());
        $environment->addExtension(new TaskListExtension());

        return new MarkdownParser($environment);
    }
}
