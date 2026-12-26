<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use BookStackFullMcp\Module\DataFolder;
use GuzzleHttp\Psr7\Stream;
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
            return $this->readResponse($clientId, $connection, $stream, $deadline);
        } catch (InvalidClientMetadata $exception) {
            return $this->refuse($clientId, $exception->getMessage());
        } catch (RuntimeException $exception) {
            return $this->refuse($clientId, 'the metadata document cannot be read: ' . $exception->getMessage());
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
    private function readResponse(string $clientId, $connection, Stream $stream, float $deadline): ClientMetadata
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

        return ClientMetadataDocument::parse(
            $clientId,
            MetadataBody::read($stream, self::MAX_BYTES, $deadline, $setReadTimeout),
            $this->data->settings()->isNative($clientId),
        );
    }

    private function refuse(string $clientId, string $reason): null
    {
        Log::info('BookStack Full MCP: client refused', ['client_id' => $clientId, 'reason' => $reason]);

        return null;
    }
}
