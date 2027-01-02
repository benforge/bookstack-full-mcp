<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use BookStackFullMcp\Module\DataFolder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Finds a public client: first in the preregistered clients of the settings,
 * then as a Client ID Metadata Document over HTTPS.
 *
 * The document is fetched only from an allowed origin, with the rules of
 * MetadataFetch, within one deadline of 5 seconds. When the settings list no
 * origin, the module first resolves and checks the host of the document
 * (MetadataAddress) within this deadline, also before it uses a cached copy,
 * and connects only to the checked address. The transfer gets only the time
 * that remains. A validated document stays in the BookStack cache for 5
 * minutes. Each refusal goes to the log.
 */
final class ClientResolver
{
    /**
     * @var array<string, ClientMetadata|null>
     */
    private array $resolved = [];

    /**
     * @param list<string>|null $nameServers the name servers of the address check (see NameResolver), or null for the name servers of /etc/resolv.conf
     */
    public function __construct(
        private readonly DataFolder $data,
        private readonly ResourceContext $context,
        private readonly ?array $nameServers = null,
    ) {}

    public function resolve(string $clientId): ?ClientMetadata
    {
        if (!array_key_exists($clientId, $this->resolved)) {
            $this->resolved[$clientId] = $this->data->settings()->client($clientId) ?? $this->cimd($clientId);
        }

        return $this->resolved[$clientId];
    }

    private function cimd(string $clientId): ?ClientMetadata
    {
        if (!ClientMetadataDocument::acceptsUrl($clientId, $this->data->settings()->clientMetadataOrigins)) {
            return $this->refuse($clientId, 'not a preregistered client nor an HTTPS metadata URL of an allowed origin');
        }

        if ($this->context->forConsent) {
            return $this->document($clientId);
        }

        // The grant identifies the client. A token request needs no redirect URIs.
        $this->context->cimdTokenClientId = $clientId;

        return new ClientMetadata($clientId, $clientId, [], $this->data->settings()->isNative($clientId));
    }

    /**
     * A validated document stays in the BookStack cache for 5 minutes. The
     * module checks it again at each use, because the settings can change.
     */
    private function document(string $clientId): ?ClientMetadata
    {
        $key = 'bookstack-full-mcp:client-metadata:' . hash('sha256', $clientId);
        $deadline = Deadline::in(5000);

        try {
            $address = $this->address($clientId, $deadline);
            $cached = $this->cached($clientId, $key);

            if ($cached instanceof ClientMetadata) {
                return $cached;
            }

            $document = MetadataFetch::document($clientId, $deadline, $address);
            $metadata = $this->parse($clientId, $document);
        } catch (InvalidClientMetadata $exception) {
            return $this->refuse($clientId, $exception->getMessage());
        }

        Cache::put($key, $document, 300);

        return $metadata;
    }

    /**
     * The only address to connect to for an origin that the settings do not
     * list, or null when the administrator listed the origins.
     *
     * @throws InvalidClientMetadata
     */
    private function address(string $clientId, Deadline $deadline): ?string
    {
        return $this->data->settings()->clientMetadataOrigins === null
            ? MetadataAddress::checked($clientId, new NameResolver($this->nameServers), $deadline)
            : null;
    }

    private function cached(string $clientId, string $key): ?ClientMetadata
    {
        $document = Cache::get($key);

        if (!is_string($document)) {
            return null;
        }

        try {
            return $this->parse($clientId, $document);
        } catch (InvalidClientMetadata) {
            // The settings changed since the module kept the document, so
            // the module reads it again.
            return null;
        }
    }

    /**
     * @throws InvalidClientMetadata
     */
    private function parse(string $clientId, string $document): ClientMetadata
    {
        return ClientMetadataDocument::parse($clientId, $document, $this->data->settings()->isNative($clientId));
    }

    /**
     * Logs the origin and the path of the client, and a reason that the module
     * writes itself. The reason never copies a message of the transport.
     */
    private function refuse(string $clientId, string $reason): null
    {
        Log::info('BookStack Full MCP: client refused', ['client' => ClientMetadataDocument::originAndPath($clientId), 'reason' => $reason]);

        return null;
    }
}
