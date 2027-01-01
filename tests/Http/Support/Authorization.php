<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

final readonly class Authorization
{
    /**
     * @param string|null $consentPage the consent HTML when the server asked for consent
     */
    public function __construct(
        public HttpResponse $response,
        public ?string $consentPage,
    ) {
    }
}
