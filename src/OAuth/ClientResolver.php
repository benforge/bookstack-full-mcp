<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use BookStackFullMcp\Module\DataFolder;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Stream;
use GuzzleHttp\RequestOptions;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Finds a public client: first in the preregistered clients of the settings,
 * then as a Client ID Metadata Document over HTTPS.
 *
 * The document is fetched only from an allowed origin, with TLS checks, no
 * redirect, a short timeout and a size limit that applies to each read. Each
 * read of the body gets only the time left before the response deadline.
 * The client asks for the document without a content coding and refuses a
 * response with a content coding.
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

        $deadline = microtime(true) + self::TIMEOUT_SECONDS;

        // The stream handler gives the body as a stream that the client reads
        // itself, so the client asks for no more bytes than the limit allows.
        // The cURL handler would push blocks of up to 16 KiB instead.
        $client = new Client(['handler' => HandlerStack::create(new StreamHandler())]);

        try {
            $response = $client->get($clientId, self::requestOptions());
        } catch (GuzzleException $exception) {
            return $this->refuse($clientId, 'the metadata document cannot be fetched: ' . $exception->getMessage());
        }

        return $this->readResponse($clientId, $response, $deadline);
    }

    /** @return array<string, mixed> */
    private static function requestOptions(): array
    {
        return [
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::VERIFY => true,
            // With the stream handler, this timeout applies to the
            // connection and to each read of the response. The reads of
            // the headers have no total limit, so a slow server of an
            // allowed origin can make them take longer. MetadataBody sets
            // the timeout of each read of the body to the time left before
            // $deadline, so a read timeout option would have no effect.
            RequestOptions::TIMEOUT => self::TIMEOUT_SECONDS,
            // Without Accept-Encoding, the server may use any content
            // coding (RFC 9110, section 12.5.3). Identity asks for none.
            RequestOptions::HEADERS => ['Accept' => 'application/json', 'Accept-Encoding' => 'identity'],
            RequestOptions::STREAM => true,
            // The body stays the stream of the connection, so the timeout
            // of each read applies to the socket. A string value would
            // make Guzzle decode the body, so the header is set above.
            RequestOptions::DECODE_CONTENT => false,
        ];
    }

    private function readResponse(string $clientId, ResponseInterface $response, float $deadline): ?ClientMetadata
    {
        $connection = $response->getBody()->detach();

        if (!is_resource($connection)) {
            return $this->refuse($clientId, 'the metadata document cannot be read: the response has no connection stream');
        }

        $stream = new Stream($connection);
        $setReadTimeout = static fn (float $seconds): bool => stream_set_timeout(
            $connection,
            (int) $seconds,
            (int) ceil(fmod($seconds, 1) * 1_000_000),
        );

        return $this->parseResponse($clientId, $response, $stream, $deadline, $setReadTimeout);
    }

    /** @param callable(float): bool $setReadTimeout */
    private function parseResponse(string $clientId, ResponseInterface $response, Stream $stream, float $deadline, callable $setReadTimeout): ?ClientMetadata
    {
        try {
            if ($response->getStatusCode() !== 200) {
                return $this->refuse($clientId, 'the metadata document has another status than 200');
            }

            MetadataBody::checkContentCoding($response->getHeaderLine('Content-Encoding'));

            return ClientMetadataDocument::parse(
                $clientId,
                MetadataBody::read($stream, self::MAX_BYTES, $deadline, $setReadTimeout),
                $this->data->settings()->isNative($clientId),
            );
        } catch (InvalidClientMetadata $exception) {
            return $this->refuse($clientId, $exception->getMessage());
        } catch (RuntimeException $exception) {
            return $this->refuse($clientId, 'the metadata document cannot be read: ' . $exception->getMessage());
        } finally {
            // Closing the stream closes the connection, so the transfer stops.
            $stream->close();
        }
    }

    private function refuse(string $clientId, string $reason): null
    {
        Log::info('BookStack Full MCP: client refused', ['client_id' => $clientId, 'reason' => $reason]);

        return null;
    }
}
