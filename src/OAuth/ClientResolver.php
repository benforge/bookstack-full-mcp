<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use BookStackFullMcp\Module\DataFolder;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Illuminate\Support\Facades\Log;

/**
 * Finds a public client: first in the preregistered clients of the settings,
 * then as a Client ID Metadata Document over HTTPS.
 *
 * The document is fetched only from an allowed origin, with TLS checks, no
 * redirect, a short timeout and a size limit that applies during the transfer.
 */
final class ClientResolver
{
    private const int MAX_BYTES = 5120;

    /**
     * @var array<string, ClientMetadata|null>
     */
    private array $resolved = [];

    public function __construct(private readonly DataFolder $data) {}

    public function resolve(string $clientId): ?ClientMetadata
    {
        if (!array_key_exists($clientId, $this->resolved)) {
            $this->resolved[$clientId] = $this->data->settings()->client($clientId) ?? $this->fetch($clientId);
        }

        return $this->resolved[$clientId];
    }

    private function fetch(string $clientId): ?ClientMetadata
    {
        if (!ClientMetadataDocument::acceptsUrl($clientId, $this->data->settings()->clientMetadataOrigins)) {
            return $this->refuse($clientId, 'not a preregistered client nor an HTTPS metadata URL of an allowed origin');
        }

        // The body goes to a bounded sink: the transfer stops at the first
        // byte over the limit, also when the server declares no size.
        $body = new MetadataBody(self::MAX_BYTES);

        try {
            $response = (new Client())->get($clientId, [
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::VERIFY => true,
                RequestOptions::TIMEOUT => 5,
                RequestOptions::CONNECT_TIMEOUT => 5,
                RequestOptions::HEADERS => ['Accept' => 'application/json'],
                RequestOptions::SINK => $body,
            ]);
        } catch (InvalidClientMetadata $exception) {
            return $this->refuse($clientId, $exception->getMessage());
        } catch (GuzzleException $exception) {
            return $this->refuse($clientId, 'the metadata document cannot be fetched: ' . $exception->getMessage());
        }

        if ($response->getStatusCode() !== 200) {
            return $this->refuse($clientId, 'the metadata document has another status than 200');
        }

        try {
            return ClientMetadataDocument::parse($clientId, (string) $body);
        } catch (InvalidClientMetadata $exception) {
            return $this->refuse($clientId, $exception->getMessage());
        }
    }

    private function refuse(string $clientId, string $reason): null
    {
        Log::info('BookStack Full MCP: client refused', ['client_id' => $clientId, 'reason' => $reason]);

        return null;
    }
}
