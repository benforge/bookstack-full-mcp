<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use RuntimeException;

final class InvalidClientMetadata extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self('Invalid client metadata: ' . $reason . '.');
    }
}
