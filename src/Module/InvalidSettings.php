<?php

declare(strict_types=1);

namespace BookStackFullMcp\Module;

use RuntimeException;

final class InvalidSettings extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self('Invalid BookStack Full MCP settings: ' . $reason . '.');
    }
}
