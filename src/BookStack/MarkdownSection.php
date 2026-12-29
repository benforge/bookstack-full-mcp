<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Entities\Tools\Markdown\CustomListItemRenderer;
use BookStack\Entities\Tools\Markdown\CustomStrikeThroughExtension;
use BookStack\Facades\Theme;
use BookStack\Theming\ThemeEvents;
use DomainException;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\TaskList\TaskListExtension;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\RawMarkupContainerInterface;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;

final readonly class MarkdownSection
{
    private const string UNLOCATED = 'Cannot locate the Markdown heading safely.';

    private Document $document;

    /** @var list<array{string, int<0, max>}>|false */
    private array|false $lines;

    private function __construct(MarkdownParser $parser, string $source)
    {
        $this->document = $parser->parse($source);
        $this->lines = preg_split('/\r\n|\n|\r/', $source, flags: PREG_SPLIT_OFFSET_CAPTURE);
    }

    public static function append(string $source, string $text): string
    {
        if ($source === '') {
            return $text;
        }

        $environment = self::environment();
        $parser = new MarkdownParser($environment);
        $changed = $source . "\n\n" . $text;
        $original = new self($parser, $source);
        $candidate = new self($parser, $changed);
        // Without a new definition, an append cannot resolve an earlier reference.
        if (count($candidate->document->getReferenceMap()) === count($original->document->getReferenceMap())) {
            return $changed;
        }

        $renderer = new HtmlRenderer($environment);
        $start = strlen($source);
        if ($original->outside($renderer, $start, $start) !== $candidate->outside($renderer, $start, strlen($changed))) {
            throw new DomainException('The new text would change the existing page content.');
        }

        return $changed;
    }

    public static function replace(PageOutline $outline, string $source, string $selector, string $text): string
    {
        $environment = self::environment();
        $parser = new MarkdownParser($environment);
        $renderer = new HtmlRenderer($environment);
        $original = new self($parser, $source);
        $original->checkRawHtml();
        $positions = $original->positions($outline);
        $section = $outline->section($selector, $positions, strlen($source));
        $newline = str_contains($source, "\r\n") ? "\r\n" : "\n";
        $space = $newline . $newline;
        $suffix = $section->end === strlen($source) ? '' : $space;

        $changed = $section->replace($source, $space . $text . $suffix);
        $candidate = new self($parser, $changed);
        $newEnd = $section->end + strlen($changed) - strlen($source);
        $outside = $original->outside($renderer, $section->start, $section->end);
        if ($outside !== $candidate->outside($renderer, $section->start, $newEnd)) {
            throw new DomainException('The new text would change the page outside the section.');
        }

        $candidate->checkRawHtml();

        return $changed;
    }

    /** @return array{list<string>, list<string>} */
    private function outside(HtmlRenderer $renderer, int $start, int $end): array
    {
        // Resolve references on the whole page. A definition can affect blocks on either side.
        $before = [];
        $after = [];
        foreach ($this->document->children() as $node) {
            [, $offset] = $this->line($node instanceof AbstractBlock ? $node->getStartLine() : null);
            if ($offset < $start) {
                $before[] = $renderer->renderNodes([$node]);
            } elseif ($offset >= $end) {
                $after[] = $renderer->renderNodes([$node]);
            }
        }

        return [$before, $after];
    }

    /** @return list<PageHeading> */
    private function positions(PageOutline $outline): array
    {
        $positions = [];
        foreach ($this->document->children() as $node) {
            if ($node instanceof Heading) {
                $positions[] = $this->position($node, $outline->headings[count($positions)] ?? null);
            }
        }

        if (count($positions) !== count($outline->headings)) {
            throw new DomainException('The Markdown headings differ from the outline.');
        }

        return $positions;
    }

    private function checkRawHtml(): void
    {
        // Raw HTML can add one heading and hide another, even when both titles and levels match.
        foreach ($this->document->iterator() as $node) {
            if ($node instanceof RawMarkupContainerInterface) {
                throw new DomainException('Cannot replace a section in Markdown that contains raw HTML.');
            }
        }
    }

    /** @return array{string, int<0, max>} */
    private function line(?int $number): array
    {
        if ($number === null) {
            throw new DomainException(self::UNLOCATED);
        }

        // CommonMark counts lines from one. Keep the original bytes and line endings.
        return $this->lines[$number - 1] ?? throw new DomainException(self::UNLOCATED);
    }

    private function position(Heading $node, ?PageHeading $heading): PageHeading
    {
        if ($heading === null || $heading->level !== $node->getLevel()) {
            throw new DomainException('The Markdown headings differ from the outline.');
        }

        [, $start] = $this->line($node->getStartLine());
        [$text, $offset] = $this->line($node->getEndLine());

        return new PageHeading($heading->id, $heading->title, $heading->level, $start, $offset + strlen($text));
    }

    private static function environment(): Environment
    {
        $environment = new Environment();
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());
        $environment->addExtension(new TaskListExtension());
        $environment->addExtension(new CustomStrikeThroughExtension());

        /** @var Environment|null $configured */
        $configured = Theme::dispatch(ThemeEvents::COMMONMARK_ENVIRONMENT_CONFIGURE, $environment);
        $environment = $configured ?? $environment;
        $environment->addRenderer(ListItem::class, new CustomListItemRenderer(), 10);

        return $environment;
    }
}
