<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * The MCP resource (RFC 8707), client and authorization of this OAuth request.
 */
final class ResourceContext
{
    public bool $forConsent;

    public ?string $cimdTokenClientId = null;

    public ?string $resource = null;

    public ?string $authorization = null;

    public function __construct()
    {
        $this->forConsent = false;
    }

    /**
     * @throws OAuthServerException
     */
    public function require(): string
    {
        return $this->resource ?? throw self::invalidTarget('The resource is unknown for this request.');
    }

    /**
     * Keeps the resource of a stored grant, and refuses another resource.
     *
     * @throws OAuthServerException
     */
    public function bindTo(string $stored): void
    {
        if ($this->resource !== null && $this->resource !== $stored) {
            throw self::invalidTarget('The resource does not match the grant.');
        }

        $this->resource = $stored;
    }

    public static function invalidTarget(string $hint): OAuthServerException
    {
        return new OAuthServerException('The requested resource is invalid.', 3, 'invalid_target', 400, $hint);
    }
}
