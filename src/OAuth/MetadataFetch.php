<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use CurlHandle;

/**
 * Fetches a Client ID Metadata Document over HTTPS with the curl extension
 * of PHP.
 *
 * One timeout of 5 seconds bounds the whole transfer: the name resolution,
 * the TCP connection, the TLS handshake, the request, the response headers
 * and the body. libcurl bounds the name resolution only with an asynchronous
 * resolver (the AsynchDNS feature), because the module turns off the signals
 * of libcurl. The client uses HTTPS only, checks the certificate and the host
 * name of the server, does not follow a redirect and does not use a proxy.
 * It asks for the document without a content coding. MetadataTransfer checks
 * the response while it comes.
 */
final class MetadataFetch
{
    /**
     * @param string $url an HTTPS URL that ClientMetadataDocument::acceptsUrl() accepts
     *
     * @return string the body of the document
     *
     * @throws InvalidClientMetadata with a reason that the module writes itself
     */
    public static function document(string $url): string
    {
        $transfer = new MetadataTransfer(5120);
        $handle = self::configure(curl_init(), $url, $transfer);

        curl_exec($handle);

        return $transfer->document(curl_errno($handle));
    }

    /**
     * The curl options of the request.
     *
     * @return array<int, mixed>
     */
    public static function options(string $url, MetadataTransfer $transfer): array
    {
        return [
            CURLOPT_URL => $url,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // An empty proxy turns off the proxies of the environment.
            CURLOPT_PROXY => '',
            // The tested path is the path of production: HTTP/1.1 only.
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            // Without Accept-Encoding, the server may use any content coding
            // (RFC 9110, section 12.5.3). Identity asks for none. curl does
            // not decode a content coding, because CURLOPT_ACCEPT_ENCODING is not set.
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Accept-Encoding: identity'],
            CURLOPT_USERAGENT => 'BookStack-Full-MCP',
            CURLOPT_TIMEOUT_MS => 5000,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => $transfer->header(...),
            CURLOPT_WRITEFUNCTION => $transfer->write(...),
        ];
    }

    private static function configure(CurlHandle|false $handle, string $url, MetadataTransfer $transfer): CurlHandle
    {
        if ($handle === false || ! curl_setopt_array($handle, self::options($url, $transfer))) {
            throw MetadataTransfer::failure(CURLE_FAILED_INIT);
        }

        return $handle;
    }
}
