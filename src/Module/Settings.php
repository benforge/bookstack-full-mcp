<?php

declare(strict_types=1);

namespace BookStackFullMcp\Module;

use BookStackFullMcp\Mcp\ToolFamilies;
use BookStackFullMcp\OAuth\ClientMetadata;
use BookStackFullMcp\OAuth\ClientMetadataDocument;
use BookStackFullMcp\OAuth\InvalidClientMetadata;

/**
 * The module settings. They live in the data folder, outside the module
 * folder, so an upgrade of the module keeps them.
 *
 * - client_metadata_origins: the HTTPS origins that may serve Client ID
 *   Metadata Documents, for example "https://claude.ai". Each origin must
 *   send the documents without a content coding.
 * - native_client_ids: the exact client_id of each native client, for
 *   example a command-line client that listens on a loopback port. It can
 *   name a preregistered client or a Client ID Metadata Document. Only
 *   these clients may use plain HTTP redirect URIs on 127.0.0.1, [::1] or
 *   localhost, with any port.
 * - clients: the preregistered public clients, with their redirect URIs.
 *   Each redirect URI must use HTTPS, or plain HTTP on a loopback host for
 *   a native client.
 * - disabled_tool_families: the families of tools that this instance does
 *   not expose. A family is a REST resource, such as "pages" or "users", or
 *   an access level, "write" or "admin". A tool is disabled when it belongs
 *   to at least one listed family.
 */
final readonly class Settings
{
    /**
     * @param list<string> $clientMetadataOrigins
     * @param list<string> $nativeClientIds
     * @param array<string, ClientMetadata> $clients
     * @param list<string> $disabledToolFamilies
     */
    private function __construct(
        public array $clientMetadataOrigins,
        private array $nativeClientIds,
        private array $clients,
        public array $disabledToolFamilies,
    ) {
    }

    public static function defaults(): self
    {
        return new self([], [], [], []);
    }

    /**
     * @param array<array-key, mixed> $settings
     *
     * @throws InvalidSettings
     */
    public static function fromArray(array $settings): self
    {
        $nativeClientIds = self::nativeClientIds($settings['native_client_ids'] ?? []);

        return new self(
            self::origins($settings['client_metadata_origins'] ?? []),
            $nativeClientIds,
            self::clients($settings['clients'] ?? [], $nativeClientIds),
            self::toolFamilies(array_key_exists('disabled_tool_families', $settings) ? $settings['disabled_tool_families'] : []),
        );
    }

    /**
     * True when the settings list this exact client_id as native. The case
     * counts.
     */
    public function isNative(string $clientId): bool
    {
        return in_array($clientId, $this->nativeClientIds, true);
    }

    public function client(string $clientId): ?ClientMetadata
    {
        return $this->clients[$clientId] ?? null;
    }

    /**
     * @return array{client_metadata_origins: list<string>, native_client_ids: list<string>, clients: list<array{client_id: string, client_name: string, redirect_uris: list<string>}>, disabled_tool_families: list<string>}
     */
    public function toArray(): array
    {
        return [
            'client_metadata_origins' => $this->clientMetadataOrigins,
            'native_client_ids' => $this->nativeClientIds,
            'clients' => array_values(array_map(static fn (ClientMetadata $client): array => [
                'client_id' => $client->clientId,
                'client_name' => $client->name,
                'redirect_uris' => $client->redirectUris,
            ], $this->clients)),
            'disabled_tool_families' => $this->disabledToolFamilies,
        ];
    }

    /**
     * @return list<string>
     */
    private static function toolFamilies(mixed $families): array
    {
        if (! is_array($families) || ! array_is_list($families)) {
            throw self::invalidFamilies('is not a list of family names');
        }

        $allowed = ToolFamilies::names();
        $valid = [];

        foreach ($families as $family) {
            if (! is_string($family)) {
                throw self::invalidFamilies('must hold only text family names');
            }

            if (! in_array($family, $allowed, true)) {
                throw self::invalidFamilies('names an unknown family');
            }

            if (in_array($family, $valid, true)) {
                throw self::invalidFamilies('names "' . $family . '" twice');
            }

            $valid[] = $family;
        }

        return $valid;
    }

    private static function invalidFamilies(string $problem): InvalidSettings
    {
        return InvalidSettings::because('disabled_tool_families ' . $problem . '. The allowed names are: ' . implode(', ', ToolFamilies::names()));
    }

    /**
     * @return list<string>
     */
    private static function origins(mixed $origins): array
    {
        if (! is_array($origins) || ! array_is_list($origins)) {
            throw InvalidSettings::because('client_metadata_origins is not a list');
        }

        $valid = [];

        foreach ($origins as $origin) {
            if (! is_string($origin) || ! self::isHttpsOrigin($origin)) {
                throw InvalidSettings::because('client_metadata_origins must hold HTTPS origins without a path, such as "https://claude.ai"');
            }

            $valid[] = $origin;
        }

        return $valid;
    }

    private static function isHttpsOrigin(string $origin): bool
    {
        $parts = parse_url($origin);

        return is_array($parts) && isset($parts['host'])
            && $origin === 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * @return list<string>
     */
    private static function nativeClientIds(mixed $clientIds): array
    {
        if (! is_array($clientIds) || ! array_is_list($clientIds)) {
            throw InvalidSettings::because('native_client_ids is not a list');
        }

        $valid = [];

        foreach ($clientIds as $clientId) {
            if (! is_string($clientId) || $clientId === '') {
                throw InvalidSettings::because('native_client_ids must hold non-empty client_id values');
            }

            $valid[] = $clientId;
        }

        return $valid;
    }

    /**
     * @param list<string> $nativeClientIds
     *
     * @return array<string, ClientMetadata>
     */
    private static function clients(mixed $clients, array $nativeClientIds): array
    {
        if (! is_array($clients) || ! array_is_list($clients)) {
            throw InvalidSettings::because('clients is not a list');
        }

        $valid = [];

        foreach ($clients as $client) {
            if (! is_array($client)) {
                throw InvalidSettings::because('each client needs its own non-empty client_id');
            }

            $clientId = self::clientId($client);
            if (isset($valid[$clientId])) {
                throw InvalidSettings::because('each client needs its own non-empty client_id');
            }

            $valid[$clientId] = self::clientMetadata($client, $clientId, in_array($clientId, $nativeClientIds, true));
        }

        return $valid;
    }

    /**
     * @param array<array-key, mixed> $client
     *
     * @return non-empty-string
     */
    private static function clientId(array $client): string
    {
        $id = $client['client_id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw InvalidSettings::because('each client needs its own non-empty client_id');
        }

        return $id;
    }

    /**
     * @param array<array-key, mixed> $client
     * @param non-empty-string $clientId
     */
    private static function clientMetadata(array $client, string $clientId, bool $native): ClientMetadata
    {
        $name = $client['client_name'] ?? $clientId;
        try {
            $redirectUris = ClientMetadataDocument::redirectUris($client['redirect_uris'] ?? null, $native);
        } catch (InvalidClientMetadata) {
            throw InvalidSettings::because('the redirect_uris of client "' . $clientId . '" are not valid: ' . ClientMetadataDocument::REDIRECT_URI_RULE);
        }

        return new ClientMetadata($clientId, is_string($name) ? $name : $clientId, $redirectUris, $native);
    }
}
