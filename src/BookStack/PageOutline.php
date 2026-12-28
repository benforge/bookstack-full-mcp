<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Util\HtmlDocument;
use DomainException;
use DOMElement;

final readonly class PageOutline
{
    /** @var list<PageHeading> */
    public array $headings;

    public function __construct(private string $html)
    {
        $document = new HtmlDocument($html);
        $headings = [];
        $offset = 0;
        foreach ($document->getBodyChildren() as $node) {
            $block = str_replace("\u{00a0}", '&nbsp;', $document->getNodeOuterHtml($node));
            if (substr($html, $offset, strlen($block)) !== $block) {
                throw new DomainException('Cannot locate the stored blocks safely.');
            }

            $end = $offset + strlen($block);
            if ($node instanceof DOMElement && preg_match('/^h([1-6])$/', $node->nodeName, $match) === 1) {
                $headings[] = new PageHeading($node->getAttribute('id'), trim($node->textContent), (int) $match[1], $offset, $end);
            }

            $offset = $end;
        }

        $this->headings = $headings;
    }

    /** @return list<array{id: string, title: string, level: int}> */
    public function summary(): array
    {
        return array_map(static fn (PageHeading $heading): array => $heading->summary(), $this->headings);
    }

    /** @param list<PageHeading>|null $positions */
    public function section(string $selector, ?array $positions = null, ?int $length = null): PageSection
    {
        $matches = array_filter($this->headings, static fn (PageHeading $h): bool => $h->id === $selector || $h->title === $selector);
        if ($selector === '' || count($matches) !== 1) {
            throw new DomainException('Select one heading by its block ID or unique title.');
        }

        $index = array_key_first($matches);
        $positions ??= $this->headings;
        $heading = $positions[$index];
        $next = $index + 1;
        while (isset($positions[$next]) && $positions[$next]->level > $heading->level) {
            ++$next;
        }

        return new PageSection($heading->end, $positions[$next]->start ?? $length ?? strlen($this->html));
    }
}
