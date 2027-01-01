<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

final readonly class AccountRevocationCounts
{
    public function __construct(public int $authorizations, public int $codes)
    {
    }
}
