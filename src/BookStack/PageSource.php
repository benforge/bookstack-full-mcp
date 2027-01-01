<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Util\HtmlDocument;
use BookStackFullMcp\Tools\PageAction;
use DomainException;
use DOMText;

final readonly class PageSource
{
    private function __construct(public int $revision, private string $html, private ?string $markdown)
    {
    }

    public static function from(GatewayResult $response): self
    {
        $page = $response->data;
        if (! is_array($page) || ($page['draft'] ?? true) !== false || ! is_int($page['revision_count'] ?? null)) {
            throw new DomainException('Select a published page.');
        }

        $html = $page['raw_html'] ?? null;
        $markdown = $page['markdown'] ?? null;
        if (! is_string($html) || ! is_string($markdown)) {
            throw new DomainException('The page source is unavailable.');
        }

        $source = self::markdownSource($markdown, $html, ($page['editor'] ?? null) === 'markdown');

        return new self($page['revision_count'], $html, $source);
    }

    public function checkRevision(mixed $expected): void
    {
        if ($expected !== $this->revision) {
            throw new DomainException('The page revision changed. Read the page again.');
        }
    }

    public function read(PageAction $action, string $selector): GatewayResult
    {
        $outline = new PageOutline($this->html);
        $result = $action === PageAction::Outline
            ? ['headings' => $outline->summary()]
            : ['content' => $outline->section($selector)->read($this->html)];

        return new GatewayResult(200, ['revision_count' => $this->revision] + $result);
    }

    /** @return array<string, string> */
    public function edit(PageAction $action, string $content, string $section, string $find): array
    {
        if (trim($content) === '') {
            throw new DomainException('Give the new text.');
        }

        $changed = $this->markdown === null
            ? $this->editHtml($action, $content, $section, $find)
            : $this->editMarkdown($this->markdown, $action, $content, $section, $find);
        // BookStack uses empty() to decide whether to clear the page.
        if (trim($changed) === '0') {
            throw new DomainException('BookStack would clear the page.');
        }

        PageText::checkIncludes($this->markdown ?? $this->html, $changed);

        return [$this->markdown === null ? 'html' : 'markdown' => $changed];
    }

    private static function markdownSource(string $markdown, string $html, bool $markdownEditor): ?string
    {
        // BookStack can keep the Markdown editor when a writer saves only HTML.
        $usesMarkdown = $markdown !== '' || ($html === '' && $markdownEditor);

        return $usesMarkdown ? $markdown : null;
    }

    private function editMarkdown(string $source, PageAction $action, string $content, string $section, string $find): string
    {
        $changed = match ($action) {
            PageAction::Append => MarkdownSection::append($source, $content),
            PageAction::ReplaceSection => MarkdownSection::replace(new PageOutline($this->html), $source, $section, $content),
            PageAction::ReplaceText => PageText::replace($source, $find, $content),
            default => throw new DomainException('Select a page edit.'),
        };

        // BookStack replaces each matching image URI throughout the page, including in code blocks.
        if (preg_match('/!\[.*?]\(.*?(data:image\/.{1,6};base64,)/', $changed) === 1) {
            throw new DomainException('Cannot save a partial edit with a base64 image. Add the image to the page gallery and use its URL, or edit the whole page.');
        }

        return $changed;
    }

    private function editHtml(PageAction $action, string $content, string $section, string $find): string
    {
        $paragraph = '<p>' . htmlspecialchars($content, ENT_NOQUOTES, 'UTF-8') . '</p>';

        return match ($action) {
            PageAction::Append => $this->html . $paragraph,
            PageAction::ReplaceSection => (new PageOutline($this->html))->section($section)->replace($this->html, $paragraph),
            PageAction::ReplaceText => $this->replaceHtmlText($find, $content),
            default => throw new DomainException('Select a page edit.'),
        };
    }

    private function replaceHtmlText(string $find, string $content): string
    {
        $document = new HtmlDocument($this->html);
        $match = null;
        foreach ($document->queryXPath('//body//text()') as $node) {
            if (! $node instanceof DOMText || ! str_contains($node->data, $find)) {
                continue;
            }

            if ($match !== null) {
                throw new DomainException('The text must occur exactly once.');
            }

            $match = $node;
        }

        if (! $match instanceof DOMText) {
            throw new DomainException('The text must occur exactly once.');
        }

        $match->data = PageText::replace($match->data, $find, $content);

        return $document->getBodyInnerHtml();
    }
}
