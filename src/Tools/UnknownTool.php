<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tools;

use RuntimeException;

final class UnknownTool extends RuntimeException
{
    public static function named(string $toolName): self
    {
        return new self(sprintf('Unknown tool "%s".', $toolName));
    }
}
