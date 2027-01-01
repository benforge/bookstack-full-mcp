<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

final readonly class PageSection
{
    public function __construct(public int $start, public int $end)
    {
    }

    public function read(string $source): string
    {
        return substr($source, $this->start, $this->end - $this->start);
    }

    public function replace(string $source, string $content): string
    {
        return substr_replace($source, $content, $this->start, $this->end - $this->start);
    }
}
