<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

/**
 * Sends a multipart form with one file, as a REST client uploads a file.
 */
final class Multipart
{
    /**
     * @param array<string, string> $headers
     * @param array<string, int|string> $fields
     */
    public static function send(string $url, array $headers, array $fields, string $fileName, string $bytes, string $field = 'file'): HttpResponse
    {
        $boundary = 'bsfm-' . bin2hex(random_bytes(12));
        $body = '';

        foreach ($fields as $name => $value) {
            $body .= sprintf("--%s\r\nContent-Disposition: form-data; name=\"%s\"\r\n\r\n%s\r\n", $boundary, $name, $value);
        }

        $body .= sprintf(
            "--%s\r\nContent-Disposition: form-data; name=\"%s\"; filename=\"%s\"\r\nContent-Type: application/octet-stream\r\n\r\n%s\r\n--%s--\r\n",
            $boundary,
            $field,
            $fileName,
            $bytes,
            $boundary,
        );

        return Http::send('POST', $url, $headers + ['Content-Type' => 'multipart/form-data; boundary=' . $boundary], $body);
    }
}
