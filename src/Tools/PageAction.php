<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tools;

enum PageAction: string
{
    case Outline = 'outline';
    case ReadSection = 'read_section';
    case Append = 'append';
    case ReplaceSection = 'replace_section';
    case ReplaceText = 'replace_text';

    public function reads(): bool
    {
        return $this === self::Outline || $this === self::ReadSection;
    }
}
