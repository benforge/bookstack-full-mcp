<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * The stored form of an opaque token. The database never holds the token itself.
 */
final class Fingerprint
{
    public static function of(string $token): string
    {
        return hash('sha256', $token);
    }
}
