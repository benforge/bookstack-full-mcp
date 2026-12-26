<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use ErrorException;

/**
 * Opens the HTTPS connection of a Client ID Metadata Document request and
 * sends the request.
 *
 * The connection, its TLS handshake and the request get only the time left
 * before the deadline. The TLS checks verify the certificate and the host
 * name. The request asks for JSON without a content coding, and asks the
 * server to close the connection after the response.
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

        $authority = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $connection = self::connect($parts['host'], $parts['port'] ?? 443, $deadline);
        $target = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        self::send($connection, implode("\r\n", [
            'GET ' . $target . ' HTTP/1.1',
            'Host: ' . $authority,
            'Accept: application/json',
            // Without Accept-Encoding, the server may use any content
            // coding (RFC 9110, section 12.5.3). Identity asks for none.
            'Accept-Encoding: identity',
            'Connection: close',
            'User-Agent: BookStack-Full-MCP',
            '',
            '',
        ]), $deadline);

        return $connection;
    }

    /**
     * @return resource
     *
     * @throws InvalidClientMetadata
     */
    private static function connect(string $host, int $port, float $deadline)
    {
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => trim($host, '[]'),
            'SNI_enabled' => true,
        ]]);

        try {
            // The timeout applies to the TCP connection and to the whole TLS handshake.
            $connection = stream_socket_client(sprintf('tls://%s:%d', $host, $port), $errorCode, $errorMessage, self::timeLeft($deadline), STREAM_CLIENT_CONNECT, $context);
        } catch (ErrorException) {
            // The host turns PHP warnings into exceptions.
            $connection = false;
        }

        if ($connection === false) {
            throw microtime(true) >= $deadline ? MetadataBody::tooLong() : self::cannotFetch();
        }

        return $connection;
    }

    /**
     * @param resource $connection
     *
     * @throws InvalidClientMetadata
     */
    private static function send($connection, string $request, float $deadline): void
    {
        $left = self::timeLeft($deadline);

        try {
            $sent = stream_set_timeout($connection, (int) $left, (int) ceil(fmod($left, 1) * 1_000_000))
                && fwrite($connection, $request) === strlen($request);
        } catch (ErrorException) {
            $sent = false;
        }

        if (!$sent) {
            fclose($connection);

            throw self::cannotFetch();
        }
    }

    /**
     * @throws InvalidClientMetadata when the deadline has passed
     */
    private static function timeLeft(float $deadline): float
    {
        $left = $deadline - microtime(true);

        if ($left <= 0) {
            throw MetadataBody::tooLong();
        }

        return $left;
    }

    private static function cannotFetch(): InvalidClientMetadata
    {
        return InvalidClientMetadata::because('the metadata document cannot be fetched');
    }
}
