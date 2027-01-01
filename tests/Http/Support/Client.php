<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

/**
 * An OAuth test client: its identifier and the redirect URI that it sends.
 */
final readonly class Client
{
    public function __construct(
        public string $id,
        public string $redirectUri,
    ) {
    }

    public function withRedirectUri(string $redirectUri): self
    {
        return new self($this->id, $redirectUri);
    }
}
