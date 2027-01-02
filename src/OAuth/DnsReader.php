<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * Reads a DNS message (RFC 1035, section 4). Each read checks that the
 * message has the bytes that it reads. A name can end with a compression
 * pointer: the module follows at most 16 pointers in one name, and each one
 * must point to an earlier byte. The message must have each record that its
 * header counts, and no byte after the last record.
 */
final readonly class DnsReader
{
    public function __construct(private string $message) {}

    /**
     * @throws InvalidClientMetadata when the message is too short
     */
    public function bytes(int $offset, int $length): string
    {
        if ($offset + $length > strlen($this->message)) {
            throw self::invalid();
        }

        return substr($this->message, $offset, $length);
    }

    /**
     * @throws InvalidClientMetadata when the message is too short
     */
    public function number(int $offset): int
    {
        $bytes = $this->bytes($offset, 2);

        return ord($bytes[0]) << 8 | ord($bytes[1]);
    }

    /**
     * Reads the records of the answer, authority and additional sections,
     * which start at this offset, to the end of the message.
     *
     * @return list<DnsRecord> the records of the answer section
     *
     * @throws InvalidClientMetadata when a record is not complete, or when bytes follow the last record
     */
    public function records(int $offset): array
    {
        $records = [];

        for ($index = $this->number(6) + $this->number(8) + $this->number(10); $index > 0; $index--) {
            [$owner, $offset] = $this->name($offset);
            $end = $offset + 10 + $this->number($offset + 8);
            $records[] = new DnsRecord(strtolower($owner), $this->number($offset), $this->number($offset + 2), $offset + 10, $this->bytes($offset + 10, $end - $offset - 10));
            $offset = $end;
        }

        if ($offset !== strlen($this->message)) {
            throw self::invalid();
        }

        return array_slice($records, 0, $this->number(6));
    }

    /**
     * @return array{string, int} the name with dots between its labels, and the offset after it
     *
     * @throws InvalidClientMetadata
     */
    public function name(int $offset): array
    {
        $labels = [];
        $end = null;
        $pointers = 0;

        while (($length = ord($this->bytes($offset, 1))) !== 0) {
            if ($length < 64) {
                $labels[] = $this->bytes($offset + 1, $length);
                $offset += 1 + $length;
            } else {
                $end ??= $offset + 2;
                $offset = $this->pointer($offset, $length, ++$pointers);
            }
        }

        return [implode('.', $labels), $end ?? $offset + 1];
    }

    /**
     * The offset that a pointer points to. The lengths 64 to 191 are
     * reserved label types, which the module refuses.
     *
     * @throws InvalidClientMetadata
     */
    private function pointer(int $offset, int $length, int $pointers): int
    {
        $target = $length >= 0xC0 ? $this->number($offset) & 0x3FFF : $offset;

        if ($target >= $offset || $pointers > 16) {
            throw self::invalid();
        }

        return $target;
    }

    public static function invalid(): InvalidClientMetadata
    {
        return InvalidClientMetadata::because('the name server gives an invalid answer for the host of the metadata URL');
    }
}
