<?php

declare(strict_types=1);

/**
 * Router script of the PHP built-in server for the MCP conformance run.
 *
 * The official suite sends no access token in server mode. This relay sends
 * each request to the test instance with the token of a test account, and
 * returns the response as it is. It keeps the method, the path, the body and
 * the other headers, Host and Origin too, so the module checks them itself.
 * A token that the client sends stays as it is.
 *
 * Environment:
 *   CONFORMANCE_UPSTREAM    Base URL of the test instance, for example http://127.0.0.1:8044.
 *   CONFORMANCE_TOKEN_FILE  Private file with the access token. The relay never writes the token.
 */

$upstream = parse_url((string) getenv('CONFORMANCE_UPSTREAM'));
$token = trim((string) file_get_contents((string) getenv('CONFORMANCE_TOKEN_FILE')));
$hopByHop = ['connection', 'content-length', 'keep-alive', 'transfer-encoding'];
$method = is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$path = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
$body = (string) file_get_contents('php://input');
$request = sprintf("%s %s HTTP/1.1\r\n", $method, $path);
$authorization = false;

// The built-in server keeps the names of the request headers as the client sent them.
foreach (apache_request_headers() as $name => $value) {
    $lower = strtolower((string) $name);
    $authorization = $authorization || $lower === 'authorization';

    if (is_string($value) && ! in_array($lower, $hopByHop, true)) {
        $request .= $name . ': ' . $value . "\r\n";
    }
}

if (! $authorization) {
    $request .= 'Authorization: Bearer ' . $token . "\r\n";
}

$request .= sprintf("Connection: close\r\nContent-Length: %d\r\n\r\n%s", strlen($body), $body);
$host = is_array($upstream) ? ($upstream['host'] ?? '') : '';
$port = is_array($upstream) ? ($upstream['port'] ?? 80) : 80;
$socket = stream_socket_client(sprintf('tcp://%s:%d', $host, $port), $errorCode, $errorMessage, 10);

if ($socket === false) {
    http_response_code(502);
    echo 'The relay could not reach the test instance: ' . $errorMessage;

    return;
}

stream_set_timeout($socket, 60);
fwrite($socket, $request);
$raw = (string) stream_get_contents($socket);
fclose($socket);

[$head, $content] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
$lines = explode("\r\n", $head);
$chunked = false;
http_response_code((int) (explode(' ', $lines[0])[1] ?? 502));

foreach (array_slice($lines, 1) as $line) {
    $name = strtolower(trim(explode(':', $line, 2)[0]));
    $chunked = $chunked || ($name === 'transfer-encoding' && str_contains(strtolower($line), 'chunked'));

    // The built-in server of the instance adds Host and X-Powered-By. The relay adds its own.
    if (str_contains($line, ':') && ! in_array($name, [...$hopByHop, 'host', 'x-powered-by'], true)) {
        header($line, false);
    }
}

if ($chunked) {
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

    $content = $decoded;
}

echo $content;
