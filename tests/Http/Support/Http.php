<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use RuntimeException;

/**
 * Minimal HTTP/1.1 client for the plain HTTP test instance. It never follows redirects.
 *
 * Each test sends its requests from its own loopback address, so the limits
 * that BookStack and the module apply to each client address count the
 * requests of one test only.
 */
final class Http
{
    private static string $sourceAddress = '127.0.0.1';

    /**
     * Sends the next requests from another loopback address. Linux routes all
     * of 127.0.0.0/8 to the loopback interface.
     */
    public static function useNewSourceAddress(): string
    {
        return self::$sourceAddress = sprintf('127.%d.%d.%d', random_int(1, 254), random_int(0, 255), random_int(1, 254));
    }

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
        $context = stream_context_create(['socket' => ['bindto' => self::$sourceAddress . ':0']]);
        $socket = stream_socket_client(sprintf('tcp://%s:%d', $parts['host'], $port), $errorCode, $errorMessage, 10, STREAM_CLIENT_CONNECT, $context);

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
        $raw = self::readBytes($socket);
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

    /** @param resource $socket */
    private static function readBytes($socket): string
    {
        $raw = (string) stream_get_contents($socket);
        $timedOut = stream_get_meta_data($socket)['timed_out'];
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        if ($timedOut || $raw === '') {
            $reason = $timedOut ? 'HTTP read timed out' : 'Empty HTTP response';
            throw new RuntimeException(sprintf('%s (%d bytes, client %s). BookStack log: %s', $reason, strlen($raw), $address, self::serverEvents($address)));
        }

        return $raw;
    }

    private static function serverEvents(string $address): string
    {
        // Only show connection events. Request URLs can contain private data.
        $path = Fixtures::get()->runPath() . '/bookstack.log';
        $pattern = '/^(?:\[\d+\] )?\[[a-zA-Z0-9 :]+\] ' . preg_quote($address, '/') . ' (Accepted|Closing)$/';
        $events = array_filter(LogLines::after($path, 0), static fn (string $line): bool => preg_match($pattern, $line) === 1);

        return $events !== [] ? implode(' | ', $events) : 'no matching connection events';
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
