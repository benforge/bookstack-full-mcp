<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * Rules for a Client ID Metadata Document (CIMD).
 *
 * The client identifier is the HTTPS URL of the document. The server reads it
 * only from the origins of the module settings, which keeps internal hosts out
 * of reach. The document must describe a public client of this server: the
 * "none" authentication method, the code flow and absolute redirect URIs
 * that RedirectUriMatcher allows. Only the module settings make a client
 * native. The document cannot, for example with its application_type.
 */
final class ClientMetadataDocument
{
    public const string REDIRECT_URI_RULE = 'redirect_uris must be absolute HTTPS URIs; plain HTTP is allowed only on 127.0.0.1, [::1] or localhost, for a client in native_client_ids';

    /**
     * The origin and the path of a client identifier, for the log. The query,
     * the fragment and the user information can hold secrets, so they are left
     * out. An identifier that is not an absolute URL gives null.
     */
    public static function originAndPath(string $clientId): ?string
    {
        $parts = parse_url($clientId);

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
    }

    public static function logIdentifier(?string $clientId): ?string
    {
        return $clientId === null ? null : (self::originAndPath($clientId) ?? $clientId);
    }

    /**
     * @param list<string> $allowedOrigins
     */
    public static function acceptsUrl(string $clientId, array $allowedOrigins): bool
    {
        $parts = parse_url($clientId);

        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || !isset($parts['host'])) {
            return false;
        }

        if (self::hasDisallowedUrlParts($parts) || in_array($parts['path'] ?? '', ['', '/'], true)) {
            return false;
        }

        $origin = 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return in_array($origin, $allowedOrigins, true);
    }

    /** @param array<string, int|string> $parts */
    private static function hasDisallowedUrlParts(array $parts): bool
    {
        return isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']);
    }

    /**
     * @throws InvalidClientMetadata
     */
    public static function parse(string $clientId, string $body, bool $native): ClientMetadata
    {
        $document = json_decode($body, true);

        if (!is_array($document) || array_is_list($document)) {
            throw InvalidClientMetadata::because('the document is not a JSON object');
        }

        if ($clientId === '' || ($document['client_id'] ?? null) !== $clientId) {
            throw InvalidClientMetadata::because('client_id is not the URL of the document');
        }

        if (($document['token_endpoint_auth_method'] ?? null) !== 'none') {
            throw InvalidClientMetadata::because('only public clients with the "none" authentication method are supported');
        }

        $name = self::clientName($document, $clientId);

        self::requireSubset($document, 'grant_types', ['authorization_code'], ['authorization_code', 'refresh_token']);
        self::requireSubset($document, 'response_types', ['code'], ['code']);

        return new ClientMetadata($clientId, $name, self::redirectUris($document['redirect_uris'] ?? null, $native), $native);
    }

    /** @param array<array-key, mixed> $document */
    private static function clientName(array $document, string $clientId): string
    {
        $name = $document['client_name'] ?? $clientId;
        if (!is_string($name)) {
            throw InvalidClientMetadata::because('client_name is not a string');
        }

        return $name;
    }

    /**
     * @return list<string>
     *
     * @throws InvalidClientMetadata
     */
    public static function redirectUris(mixed $uris, bool $native): array
    {
        if (!is_array($uris) || $uris === [] || !array_is_list($uris)) {
            throw InvalidClientMetadata::because('redirect_uris is not a list of absolute URIs');
        }

        $valid = [];

        foreach ($uris as $uri) {
            if (!is_string($uri) || !RedirectUriMatcher::isAllowed($uri, $native)) {
                throw InvalidClientMetadata::because(self::REDIRECT_URI_RULE);
            }

            $valid[] = $uri;
        }

        return $valid;
    }

    /**
     * @param array<array-key, mixed> $document
     * @param list<string> $default
     * @param list<string> $supported
     *
     * @throws InvalidClientMetadata
     */
    private static function requireSubset(array $document, string $field, array $default, array $supported): void
    {
        $values = $document[$field] ?? $default;

        if (!is_array($values) || array_filter($values, static fn (mixed $value): bool => !in_array($value, $supported, true)) !== []) {
            throw InvalidClientMetadata::because($field . ' asks for more than ' . implode(' and ', $supported));
        }
    }
}
