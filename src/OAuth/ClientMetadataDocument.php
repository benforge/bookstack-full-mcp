<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use Illuminate\Support\Str;

/**
 * Rules for a Client ID Metadata Document (CIMD).
 *
 * The client identifier is the HTTPS URL of the document. When the module
 * settings list origins, the server reads it only from these origins. Without
 * the list, it reads it from any HTTPS origin whose host has no internal
 * address (MetadataAddress). The document must describe a public client of this server: the
 * "none" authentication method, the code flow and absolute redirect URIs
 * that RedirectUriMatcher allows. Only the module settings make a client
 * native. The document cannot, for example with its application_type.
 */
final class ClientMetadataDocument
{
    /**
     * The origin and the path of a client identifier, for the log. The query,
     * the fragment and the user information can hold secrets, so they are left
     * out. An identifier that is not an absolute URL gives null. The result
     * has at most logLength() characters.
     */
    public static function originAndPath(string $clientId): ?string
    {
        $parts = parse_url($clientId);

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return self::bounded($parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? ''));
    }

    public static function logIdentifier(?string $clientId): ?string
    {
        return $clientId === null ? null : (self::originAndPath($clientId) ?? self::bounded($clientId));
    }

    /** The length of the stored client identifiers. */
    public static function logLength(): int
    {
        return 2048;
    }

    /**
     * The first logLength() characters of a client identifier, for the log. A
     * caller can give a longer identifier than the stored ones, for example
     * in a request or in an option of a console command.
     */
    public static function bounded(string $clientId): string
    {
        return Str::substr($clientId, 0, self::logLength());
    }

    /**
     * The redirect URIs that a client may use, for an error message.
     */
    public static function redirectUriRule(bool $native): string
    {
        return $native
            ? 'redirect_uris must be absolute HTTPS URIs, or plain HTTP URIs on 127.0.0.1, [::1] or localhost'
            : 'redirect_uris must be absolute HTTPS URIs; plain HTTP is allowed only on 127.0.0.1, [::1] or localhost, for a client in native_client_ids';
    }

    /**
     * @param list<string>|null $allowedOrigins null allows every origin
     * @phpstan-assert-if-true non-empty-string $clientId
     */
    public static function acceptsUrl(string $clientId, ?array $allowedOrigins): bool
    {
        $parts = parse_url($clientId);

        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || !isset($parts['host'])) {
            return false;
        }

        if (self::hasDisallowedUrlParts($parts) || in_array($parts['path'] ?? '', ['', '/'], true)) {
            return false;
        }

        $origin = 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return $allowedOrigins === null || in_array($origin, $allowedOrigins, true);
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

        self::requireSubset($document, 'grant_types', ['authorization_code', 'refresh_token']);
        self::requireSubset($document, 'response_types', ['code']);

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
                throw InvalidClientMetadata::because(self::redirectUriRule($native));
            }

            $valid[] = $uri;
        }

        return $valid;
    }

    /**
     * Refuses a field that asks for a value outside the supported ones. A
     * missing field asks for nothing more than the defaults, which are
     * supported.
     *
     * @param array<array-key, mixed> $document
     * @param list<string> $supported
     *
     * @throws InvalidClientMetadata
     */
    private static function requireSubset(array $document, string $field, array $supported): void
    {
        $values = $document[$field] ?? [];

        if (!is_array($values) || array_filter($values, static fn (mixed $value): bool => !in_array($value, $supported, true)) !== []) {
            throw InvalidClientMetadata::because($field . ' asks for more than ' . implode(' and ', $supported));
        }
    }
}
