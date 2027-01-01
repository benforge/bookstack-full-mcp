<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

final readonly class TokenSet
{
    public function __construct(
        public string $accessToken,
        public string $refreshToken,
        public string $scope,
    ) {
    }

    /**
     * @param array<array-key, mixed> $response
     */
    public static function from(array $response): self
    {
        $scope = Json::get($response, 'scope');

        return new self(
            Json::string($response, 'access_token'),
            Json::string($response, 'refresh_token'),
            is_string($scope) ? $scope : '',
        );
    }
}
