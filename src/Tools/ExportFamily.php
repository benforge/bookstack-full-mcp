<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tools;

enum ExportFamily: string
{
    case Page = 'page';
    case Chapter = 'chapter';
    case Book = 'book';

    public function path(): string
    {
        return $this->value . 's';
    }
}
