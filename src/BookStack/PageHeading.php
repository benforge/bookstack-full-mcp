<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

final readonly class PageHeading
{
    public function __construct(
        public string $id,
        public string $title,
        public int $level,
        public int $start,
        public int $end,
    ) {
    }

    /** @return array{id: string, title: string, level: int} */
    public function summary(): array
    {
        return ['id' => $this->id, 'title' => $this->title, 'level' => $this->level];
    }
}
