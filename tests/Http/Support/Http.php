<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use RuntimeException;

/**
 * Minimal HTTP/1.1 client for the plain HTTP test instance. It never follows redirects.
 */
final class Http
{
    /**
     * @param array<string, string> $headers
     * @param array<string, string>|string|null $body a form when it is an array
     */
    public static function send(
        string $method,
        string $url,
        array $headers = [],
        array|string|null $body = null,
        ?CookieJar $cookies = null,
    ): HttpResponse {
        $socket = self::open($method, $url, $headers, $body, $cookies);

        return self::read($socket, $cookies);
    }

    /**
     * Sends all requests before it reads the first response, so the server
     * handles them at the same time.
     *
     * With a pause, it waits that many seconds after each request, so the
     * server starts them in order. The callback runs after the last pause,
     * before the first read: for example, to release a lock that the
     * requests wait for.
     *
     * @param list<array{string, string, array<string, string>, array<string, string>|string|null}> $requests
     * @param (callable(): void)|null $beforeRead
     *
     * @return list<HttpResponse>
     */
    public static function parallel(array $requests, float $pause = 0.0, ?callable $beforeRead = null): array
    {
        $sockets = [];

        foreach ($requests as [$method, $url, $headers, $body]) {
            $sockets[] = self::open($method, $url, $headers, $body, null);

            if ($pause > 0) {
                usleep((int) ($pause * 1_000_000));
            }
        }

        if ($beforeRead !== null) {
            $beforeRead();
        }

        return array_map(static fn ($socket): HttpResponse => self::read($socket, null), $sockets);
    }

    /**
     * @param array<array-key, mixed> $payload
     * @param array<string, string> $headers
     */
    public static function json(string $method, string $url, array $payload, array $headers = []): HttpResponse
    {
        return self::send($method, $url, $headers + [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ], json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string>|string|null $body
     *
     * @return resource
     */
    private static function open(string $method, string $url, array $headers, array|string|null $body, ?CookieJar $cookies)
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'http' || ! isset($parts['host'])) {
            throw new RuntimeException(sprintf('Only plain HTTP test URLs are supported: %s', $url));
        }

        $port = $parts['port'] ?? 80;
        $target = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $request = self::wireRequest($method, $parts['host'], $port, $target, $headers, $body, $cookies);
        $socket = stream_socket_client(sprintf('tcp://%s:%d', $parts['host'], $port), $errorCode, $errorMessage, 10);

        if ($socket === false) {
            throw new RuntimeException(sprintf('%s %s failed: %s', $method, $url, $errorMessage));
        }

        stream_set_timeout($socket, 30);
        fwrite($socket, $request);

        return $socket;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string>|string|null $body
     */
    private static function wireRequest(string $method, string $host, int $port, string $target, array $headers, array|string|null $body, ?CookieJar $cookies): string
    {
        if (is_array($body)) {
            $headers += ['Content-Type' => 'application/x-www-form-urlencoded'];
            $body = http_build_query($body);
        }

        if ($cookies instanceof CookieJar && $cookies->header() !== '') {
            $headers['Cookie'] = $cookies->header();
        }

        $body ??= '';

        $request = sprintf("%s %s HTTP/1.1\r\nHost: %s:%d\r\nConnection: close\r\nContent-Length: %d\r\n", $method, $target, $host, $port, strlen($body));

        foreach ($headers as $name => $value) {
            $request .= $name . ': ' . $value . "\r\n";
        }

        return $request . "\r\n" . $body;
    }

    /**
     * @param resource $socket
     */
    private static function read($socket, ?CookieJar $cookies): HttpResponse
    {
        $raw = (string) stream_get_contents($socket);
        fclose($socket);

        [$head, $content] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $lines = explode("\r\n", $head);
        $status = (int) (explode(' ', $lines[0])[1] ?? 0);
        $received = [];

        foreach (array_slice($lines, 1) as $line) {
            $header = explode(':', $line, 2);

            if (count($header) === 2) {
                $received[strtolower(trim($header[0]))][] = trim($header[1]);
            }
        }

        if (in_array('chunked', $received['transfer-encoding'] ?? [], true)) {
            $content = self::decodeChunked($content);
        }

        $cookies?->store($received['set-cookie'] ?? []);

        return new HttpResponse($status, $received, $content);
    }

    private static function decodeChunked(string $content): string
    {
        $decoded = '';

        while ($content !== '') {
            [$size, $rest] = array_pad(explode("\r\n", $content, 2), 2, '');
            $length = (int) hexdec(trim(explode(';', $size)[0]));

            if ($length === 0) {
                break;
            }

            $decoded .= substr($rest, 0, $length);
            $content = substr($rest, $length + 2);
        }

        return $decoded;
    }
}
