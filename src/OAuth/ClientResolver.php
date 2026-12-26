<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use BookStackFullMcp\Module\DataFolder;
use GuzzleHttp\Psr7\Stream;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Finds a public client: first in the preregistered clients of the settings,
 * then as a Client ID Metadata Document over HTTPS.
 *
 * The document is fetched only from an allowed origin, with TLS checks, no
 * redirect, a size limit that applies to each read and one deadline for the
 * whole request. Each read of the response gets only the time left before
 * this deadline. The client asks for the document without a content coding
 * and refuses a response with a content coding.
 */
final class ClientResolver
{
    private const int MAX_BYTES = 5120;

    private const int TIMEOUT_SECONDS = 5;

    private const int CACHE_SECONDS = 300;

    /**
     * @var array<string, ClientMetadata|null>
     */
    private array $resolved = [];

    public function __construct(private readonly DataFolder $data) {}

    public function resolve(string $clientId): ?ClientMetadata
    {
        if (!array_key_exists($clientId, $this->resolved)) {
            $this->resolved[$clientId] = $this->data->settings()->client($clientId) ?? $this->document($clientId);
        }

        return $this->resolved[$clientId];
    }

    /**
     * A validated document stays in the BookStack cache for 5 minutes. The
     * module checks it again at each use, because the settings can change.
     */
    private function document(string $clientId): ?ClientMetadata
    {
        if (!ClientMetadataDocument::acceptsUrl($clientId, $this->data->settings()->clientMetadataOrigins)) {
            return $this->refuse($clientId, 'not a preregistered client nor an HTTPS metadata URL of an allowed origin');
        }

        $key = 'bookstack-full-mcp:client-metadata:' . hash('sha256', $clientId);
        $cached = $this->cached($clientId, $key);

        if ($cached instanceof ClientMetadata) {
            return $cached;
        }

        $document = $this->fetch($clientId);

        if ($document === null) {
            return null;
        }

        try {
            $metadata = $this->parse($clientId, $document);
        } catch (InvalidClientMetadata $exception) {
            return $this->refuse($clientId, $exception->getMessage());
        }

        Cache::put($key, $document, self::CACHE_SECONDS);

        return $metadata;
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
            // The settings changed since the module kept the document.
            Cache::forget($key);

            return null;
        }
    }

    /**
     * @return string|null the document, or null when the module refuses the client
     */
    private function fetch(string $clientId): ?string
    {
        // One deadline bounds the connection, the TLS handshake, the request,
        // the response headers and the body.
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;

        try {
            $connection = MetadataConnection::open($clientId, $deadline);
        } catch (InvalidClientMetadata $exception) {
            return $this->refuse($clientId, $exception->getMessage());
        }

        $stream = new Stream($connection);

        try {
            return $this->readResponse($connection, $stream, $deadline);
        } catch (InvalidClientMetadata $exception) {
            return $this->refuse($clientId, $exception->getMessage());
        } catch (RuntimeException) {
            return $this->refuse($clientId, 'Invalid client metadata: the metadata document cannot be read.');
        } finally {
            // Closing the stream closes the connection, so the transfer stops.
            $stream->close();
        }
    }

    /**
     * @param resource $connection
     *
     * @throws InvalidClientMetadata
     * @throws RuntimeException
     */
    private function readResponse($connection, Stream $stream, float $deadline): string
    {
        $setReadTimeout = static fn (float $seconds): bool => stream_set_timeout(
            $connection,
            (int) $seconds,
            (int) ceil(fmod($seconds, 1) * 1_000_000),
        );
        $head = MetadataHead::read($stream, $deadline, $setReadTimeout);

        if ($head->status !== 200) {
            throw InvalidClientMetadata::because('the metadata document has another status than 200');
        }

        MetadataBody::checkContentCoding($head->contentCoding);

        if ($head->chunked && stream_filter_append($connection, 'dechunk', STREAM_FILTER_READ) === false) {
            throw InvalidClientMetadata::because('the client cannot decode the chunked body');
        }

        return MetadataBody::read($stream, self::MAX_BYTES, $deadline, $setReadTimeout);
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
