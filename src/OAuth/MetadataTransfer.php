<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use CurlHandle;

/**
 * Receives the response to a Client ID Metadata Document request from curl,
 * and gives the document or the reason of its refusal.
 *
 * curl gives each header line to header() and each part of the body to
 * write(). When one of them refuses the response, it returns another size
 * than the size it got, so curl stops the transfer at once. So the client
 * checks the head before the body, and keeps at most the size limit plus
 * one byte of the body, also when the server declares no size.
 *
 * The reasons are written by the module. They never copy a message of curl.
 */
final class MetadataTransfer
{
    private string $head;

    private string $body;

    private ?InvalidClientMetadata $refusal = null;

    public function __construct(private readonly int $limit)
    {
        $this->head = '';
        $this->body = '';
    }

    /**
     * The header function of curl: gets one line of the head, with its line end.
     */
    public function header(CurlHandle $handle, string $line): int
    {
        $content = rtrim($line, "\r\n");
        $this->head .= $content . "\r\n";

        if (strlen($this->head) > 8192) {
            return $this->refuse(InvalidClientMetadata::because('the response headers are larger than 8192 bytes'));
        }

        return $content === '' ? $this->endHead(strlen($line)) : strlen($line);
    }

    /**
     * The write function of curl: gets one part of the body.
     */
    public function write(CurlHandle $handle, string $data): int
    {
        $this->body .= substr($data, 0, $this->limit + 1 - strlen($this->body));

        if (strlen($this->body) > $this->limit) {
            return $this->refuse(InvalidClientMetadata::because(sprintf('the document is larger than %d bytes (the client read %d bytes)', $this->limit, strlen($this->body))));
        }

        return strlen($data);
    }

    /**
     * @param int $error the result of the transfer, as from curl_errno()
     *
     * @return string the body of the document
     *
     * @throws InvalidClientMetadata
     */
    public function document(int $error): string
    {
        if ($this->refusal instanceof InvalidClientMetadata) {
            throw $this->refusal;
        }

        return $error === CURLE_OK ? $this->body : throw self::failure($error);
    }

    /**
     * The refusal for a transfer error of curl, with a reason that the module writes itself.
     */
    public static function failure(int $error): InvalidClientMetadata
    {
        return InvalidClientMetadata::because(match ($error) {
            CURLE_OPERATION_TIMEDOUT => 'the document takes longer than the response timeout',
            CURLE_PARTIAL_FILE => 'the response ends before the end of the document',
            default => 'the metadata document cannot be fetched',
        });
    }

    /**
     * Checks the head at its empty line. An interim response (1xx) comes
     * before the final head, so the client waits for the next head.
     */
    private function endHead(int $size): int
    {
        try {
            $head = MetadataHead::parse($this->head);
            $this->head = '';

            if ($head->status < 200) {
                return $size;
            }

            $head->checkDocument();
        } catch (InvalidClientMetadata $refusal) {
            return $this->refuse($refusal);
        }

        return $size;
    }

    private function refuse(InvalidClientMetadata $refusal): int
    {
        $this->refusal = $refusal;

        // Any other size than the size of the data stops the transfer.
        return 0;
    }
}
