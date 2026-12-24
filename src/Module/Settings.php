<?php

declare(strict_types=1);

namespace BookStackFullMcp\Module;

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
 */
final readonly class Settings
{
    /**
     * @param list<string> $clientMetadataOrigins
     * @param list<string> $nativeClientIds
     * @param array<string, ClientMetadata> $clients
     */
    private function __construct(
        public array $clientMetadataOrigins,
        private array $nativeClientIds,
        private array $clients,
    ) {}

    public static function defaults(): self
    {
        return new self([], [], []);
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
     * @return array{client_metadata_origins: list<string>, native_client_ids: list<string>, clients: list<array{client_id: string, client_name: string, redirect_uris: list<string>}>}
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
        ];
    }

    /**
     * @return list<string>
     */
    private static function origins(mixed $origins): array
    {
        if (!is_array($origins) || !array_is_list($origins)) {
            throw InvalidSettings::because('client_metadata_origins is not a list');
        }

        $valid = [];

        foreach ($origins as $origin) {
            $parts = is_string($origin) ? parse_url($origin) : false;
            $exact = is_array($parts) && isset($parts['host'])
                && $origin === 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

            if (!is_string($origin) || !$exact) {
                throw InvalidSettings::because('client_metadata_origins must hold HTTPS origins without a path, such as "https://claude.ai"');
            }

            $valid[] = $origin;
        }

        return $valid;
    }

    /**
     * @return list<string>
     */
    private static function nativeClientIds(mixed $clientIds): array
    {
        if (!is_array($clientIds) || !array_is_list($clientIds)) {
            throw InvalidSettings::because('native_client_ids is not a list');
        }

        $valid = [];

        foreach ($clientIds as $clientId) {
            if (!is_string($clientId) || $clientId === '') {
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
        if (!is_array($clients) || !array_is_list($clients)) {
            throw InvalidSettings::because('clients is not a list');
        }

        $valid = [];

        foreach ($clients as $client) {
            $clientId = is_array($client) ? ($client['client_id'] ?? null) : null;

            if (!is_array($client) || !is_string($clientId) || $clientId === '' || isset($valid[$clientId])) {
                throw InvalidSettings::because('each client needs its own non-empty client_id');
            }

            $name = $client['client_name'] ?? $clientId;
            $native = in_array($clientId, $nativeClientIds, true);

            try {
                $redirectUris = ClientMetadataDocument::redirectUris($client['redirect_uris'] ?? null, $native);
            } catch (InvalidClientMetadata) {
                throw InvalidSettings::because('the redirect_uris of client "' . $clientId . '" are not valid: ' . ClientMetadataDocument::REDIRECT_URI_RULE);
            }

            $valid[$clientId] = new ClientMetadata($clientId, is_string($name) ? $name : $clientId, $redirectUris, $native);
        }

        return $valid;
    }
}
