<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use DomainException;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\TaskList\TaskListExtension;
use League\CommonMark\Parser\MarkdownParser;

final class MarkdownSection
{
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
        foreach (self::parser()->parse($source)->children() as $node) {
            if (! $node instanceof Heading) {
                continue;
            }

            $heading = $outline->headings[count($positions)] ?? null;
            if (! $heading instanceof PageHeading || $heading->level !== $node->getLevel()) {
                throw new DomainException('The Markdown headings differ from the outline.');
            }

            // CommonMark counts lines from one. Keep the original bytes and line endings.
            $first = $lines[($node->getStartLine() ?? 0) - 1] ?? null;
            $last = $lines[($node->getEndLine() ?? 0) - 1] ?? null;
            if ($first === null || $last === null) {
                throw new DomainException('Cannot locate the Markdown heading safely.');
            }

            $positions[] = new PageHeading($heading->id, $heading->title, $heading->level, $first[1], $last[1] + strlen($last[0]));
        }

        if (count($positions) !== count($outline->headings)) {
            throw new DomainException('The Markdown headings differ from the outline.');
        }

        return $positions;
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
