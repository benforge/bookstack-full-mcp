<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * One DNS query for the A (1) or AAAA (28) records of a name, and the check
 * of its answer (RFC 1035, section 4).
 *
 * The answer must be a response with the ID of the query, and its only
 * question must be the query: the same name without case, type and class.
 * The module follows the CNAME chain from the name, 8 links at most, and
 * keeps only the records of the asked type for the last name of the chain.
 * A name with a CNAME has no other data and one target (RFC 2181, section
 * 10.1): the module refuses an answer with a CNAME and an A or AAAA record
 * for the same name, or with two CNAME targets for it.
 * It refuses a truncated answer, because it does not ask again over TCP.
 */
final readonly class DnsQuery
{
    public function __construct(public string $name, public int $type, public int $id) {}

    /**
     * The query, with the "recursion desired" flag.
     */
    public function packet(): string
    {
        $labels = '';

        foreach (explode('.', $this->name) as $label) {
            $labels .= chr(strlen($label)) . $label;
        }

        return pack('n6', $this->id, 0x0100, 1, 0, 0, 0) . $labels . "\0" . pack('n2', $this->type, 1);
    }

    /**
     * The check of an answer whose ID is the ID of this query.
     *
     * @return list<string>|null the addresses, or null when the server fails (SERVFAIL) or refuses (REFUSED)
     *
     * @throws InvalidClientMetadata when the answer is not valid, or is truncated
     */
    public function answer(DnsReader $reply): ?array
    {
        $flags = $reply->number(2);

        if (($flags & 0x8000) === 0 || $reply->number(4) !== 1) {
            throw DnsReader::invalid();
        }

        if (($flags & 0x0200) !== 0) {
            throw InvalidClientMetadata::because('the name server gives a truncated answer for the host of the metadata URL');
        }

        $records = $reply->records($this->question($reply));

        return match ($flags & 0x000F) {
            0 => $this->addresses($reply, $records),
            3 => [],
            2, 5 => null,
            default => throw DnsReader::invalid(),
        };
    }

    /**
     * @return int the offset after the question
     *
     * @throws InvalidClientMetadata
     */
    private function question(DnsReader $reply): int
    {
        [$name, $offset] = $reply->name(12);

        if (strcasecmp($name, $this->name) !== 0 || $reply->number($offset) !== $this->type || $reply->number($offset + 2) !== 1) {
            throw DnsReader::invalid();
        }

        return $offset + 4;
    }

    /**
     * @param list<DnsRecord> $records the records of the answer section
     *
     * @return list<string>
     *
     * @throws InvalidClientMetadata
     */
    private function addresses(DnsReader $reply, array $records): array
    {
        $aliases = [];
        // A name with only records of the other type has an empty list.
        $addresses = [];

        foreach ($records as $record) {
            if ($record->is(5)) {
                $aliases[$record->owner] = self::alias($reply, $record, $aliases[$record->owner] ?? null);
            } elseif ($record->is(1) || $record->is(28)) {
                $addresses[$record->owner] = [...$addresses[$record->owner] ?? [], ...$this->address($record)];
            }
        }

        if (array_intersect_key($aliases, $addresses) !== []) {
            throw DnsReader::invalid();
        }

        return $addresses[$this->lastName($aliases)] ?? [];
    }

    /**
     * The target of a CNAME record, which must end with the data of the
     * record, and which must be the target of an earlier CNAME record of the
     * same name.
     *
     * @throws InvalidClientMetadata
     */
    private static function alias(DnsReader $reply, DnsRecord $record, ?string $earlier): string
    {
        [$target, $after] = $reply->name($record->offset);
        $target = strtolower($target);
        $valid = $after === $record->offset + strlen($record->data) && ($earlier ?? $target) === $target;

        return $valid ? $target : throw DnsReader::invalid();
    }

    /**
     * The address of an A or AAAA record, when it has the asked type. Each A
     * record must have 4 bytes, and each AAAA record 16 bytes (RFC 1035,
     * section 3.4.1; RFC 3596, section 2.2), also when it has the other type.
     *
     * @return list<string>
     *
     * @throws InvalidClientMetadata
     */
    private function address(DnsRecord $record): array
    {
        $address = strlen($record->data) === ($record->type === 1 ? 4 : 16) ? inet_ntop($record->data) : false;

        if ($address === false) {
            throw DnsReader::invalid();
        }

        return $record->type === $this->type ? [$address] : [];
    }

    /**
     * @param array<string, string> $aliases the target of each name, in lowercase
     *
     * @throws InvalidClientMetadata
     */
    private function lastName(array $aliases): string
    {
        $name = strtolower($this->name);

        for ($links = 0; isset($aliases[$name]); $links++) {
            if ($links === 8) {
                throw InvalidClientMetadata::because('the host of the metadata URL has a CNAME chain of more than 8 links');
            }

            $name = $aliases[$name];
        }

        return $name;
    }
}
