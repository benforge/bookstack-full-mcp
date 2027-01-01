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
        public string $redirectUri,
    ) {
    }

    /**
     * The session data of a validated request. The redirect URI is the one
     * that the consent page showed. It stays apart from the query: League
     * would bind the code to a redirect URI of the query.
     *
     * @return array{query: array<string, string>, resource: string, redirect_uri: string}
     */
    public static function sessionData(ServerRequestInterface $validated, string $resource, string $redirectUri): array
    {
        $fields = ['response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'code_challenge', 'code_challenge_method'];
        $query = array_intersect_key($validated->getQueryParams(), array_flip($fields));

        return ['query' => array_filter($query, is_string(...)), 'resource' => $resource, 'redirect_uri' => $redirectUri];
    }

    public static function fromSession(mixed $value): ?self
    {
        if (! is_array($value) || ! is_array($value['query'] ?? null) || ! is_string($value['resource'] ?? null) || ! is_string($value['redirect_uri'] ?? null)) {
            return null;
        }

        $query = [];
        foreach ($value['query'] as $name => $parameter) {
            if (! is_string($name) || ! is_string($parameter)) {
                return null;
            }

            $query[$name] = $parameter;
        }

        return new self($query, $value['resource'], $value['redirect_uri']);
    }

    public function request(string $endpoint): ServerRequestInterface
    {
        return (new ServerRequest('GET', $endpoint))->withQueryParams($this->query);
    }
}
