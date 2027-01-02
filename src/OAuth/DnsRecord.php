<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * One resource record of a DNS message (RFC 1035, section 4.1.3).
 */
final readonly class DnsRecord
{
    /**
     * @param string $owner the name of the record, in lowercase
     * @param int $offset the offset of the data in the message
     */
    public function __construct(
        public string $owner,
        public int $type,
        public int $dnsClass,
        public int $offset,
        public string $data,
    ) {}

    /**
     * True for a record of this type in the class IN.
     */
    public function is(int $type): bool
    {
        return $this->dnsClass === 1 && $this->type === $type;
    }
}
