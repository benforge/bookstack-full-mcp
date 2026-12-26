<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use ErrorException;

/**
 * Opens the HTTPS connection of a Client ID Metadata Document request and
 * sends the request.
 *
 * The connection and its TLS handshake get only the time left before the
 * deadline. PHP checks the certificate and the host name of the server. The
 * request asks for JSON without a content coding, and asks the server to
 * close the connection after the response.
 */
final class MetadataConnection
{
    /**
     * @param string $url      an HTTPS URL that ClientMetadataDocument::acceptsUrl() accepts
     * @param float  $deadline the time, as from microtime(true), after which the request stops
     *
     * @return resource the connection, before the response
     *
     * @throws InvalidClientMetadata when the connection or the request fails, or the deadline passes first
     */
    public static function open(string $url, float $deadline)
    {
        $parts = parse_url($url);

        if (!is_array($parts) || !isset($parts['host'])) {
            throw self::cannotFetch();
        }

        $connection = self::connect($parts['host'], $parts['port'] ?? 443, $deadline);

        try {
            // The request is small, so the write does not wait for the server.
            // A connection that the server closed makes the response fail.
            fwrite($connection, self::request($parts));
        } catch (ErrorException) {
            // The host turns PHP warnings into exceptions.
            throw self::cannotFetch();
        }

        return $connection;
    }

    /**
     * The request for the document.
     *
     * @param array{host: string, port?: int, path?: string, query?: string} $parts the parts of the URL, as from parse_url()
     */
    public static function request(array $parts): string
    {
        $target = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        return implode("\r\n", [
            'GET ' . $target . ' HTTP/1.1',
            'Host: ' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''),
            'Accept: application/json',
            // Without Accept-Encoding, the server may use any content
            // coding (RFC 9110, section 12.5.3). Identity asks for none.
            'Accept-Encoding: identity',
            'Connection: close',
            'User-Agent: BookStack-Full-MCP',
            '',
            '',
        ]);
    }

    /**
     * Applies a timeout in seconds to the next read of the connection.
     *
     * @param resource $connection
     */
    public static function setReadTimeout($connection, float $seconds): bool
    {
        return stream_set_timeout($connection, (int) $seconds, (int) ceil(fmod($seconds, 1) * 1_000_000));
    }

    /**
     * @return resource
     *
     * @throws InvalidClientMetadata
     */
    private static function connect(string $host, int $port, float $deadline)
    {
        $left = $deadline - microtime(true);

        if ($left <= 0) {
            throw MetadataBody::tooLong();
        }

        // PHP also checks the host name of the certificate by default.
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'allow_self_signed' => false]]);

        try {
            // The timeout applies to the TCP connection and to the whole TLS handshake.
            $connection = stream_socket_client(sprintf('tls://%s:%d', $host, $port), $errorCode, $errorMessage, $left, STREAM_CLIENT_CONNECT, $context);
        } catch (ErrorException) {
            $connection = false;
        }

        if ($connection === false) {
            throw microtime(true) >= $deadline ? MetadataBody::tooLong() : self::cannotFetch();
        }

        return $connection;
    }

    private static function cannotFetch(): InvalidClientMetadata
    {
        return InvalidClientMetadata::because('the metadata document cannot be fetched');
    }
}
