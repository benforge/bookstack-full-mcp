<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;

final readonly class PendingAuthorization
{
    /** @param array<string, string> $query */
    private function __construct(
        private array $query,
        public string $resource,
    ) {
    }

    /** @return array{query: array<string, string>, resource: string} */
    public static function sessionData(ServerRequestInterface $validated, string $resource): array
    {
        $fields = ['response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'code_challenge', 'code_challenge_method'];
        $query = array_intersect_key($validated->getQueryParams(), array_flip($fields));

        return ['query' => array_filter($query, is_string(...)), 'resource' => $resource];
    }

    public static function fromSession(mixed $value): ?self
    {
        if (! is_array($value) || ! is_array($value['query'] ?? null) || ! is_string($value['resource'] ?? null)) {
            return null;
        }

        $query = [];
        foreach ($value['query'] as $name => $parameter) {
            if (! is_string($name) || ! is_string($parameter)) {
                return null;
            }

            $query[$name] = $parameter;
        }

        return new self($query, $value['resource']);
    }

    public function request(string $endpoint): ServerRequestInterface
    {
        return (new ServerRequest('GET', $endpoint))->withQueryParams($this->query);
    }
}
