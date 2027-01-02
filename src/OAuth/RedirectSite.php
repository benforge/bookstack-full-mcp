<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use InvalidArgumentException;

/**
 * The site of a redirect URI, as the consent page shows it (MCP
 * authorization, "Localhost Redirect URI Risks"): the host as the URI gives
 * it, without an IDN conversion, and whether this host is on the computer of
 * the user. A host is local when it is one of the loopback hosts of
 * RedirectUriMatcher, in any letter case and with any scheme.
 */
final readonly class RedirectSite
{
    private function __construct(
        public string $host,
        public bool $local,
    ) {}

    /**
     * @throws InvalidArgumentException when the URI has no host
     */
    public static function fromUri(string $uri): self
    {
        $host = parse_url($uri, PHP_URL_HOST);

        if (!is_string($host)) {
            throw new InvalidArgumentException('The redirect URI has no host.');
        }

        return new self($host, in_array(strtolower($host), RedirectUriMatcher::loopbackHosts(), true));
    }
}
