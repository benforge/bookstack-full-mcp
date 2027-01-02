<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * Checks the host of a metadata URL whose origin the administrator did not
 * list, before any connection.
 *
 * The module resolves a host name to its IPv4 and IPv6 addresses itself
 * (NameResolver), within the deadline of the read. It checks all the
 * addresses of both families, and refuses the host when one address is
 * internal (InternalAddress). MetadataFetch then connects only to the chosen
 * address, so a second resolution cannot give another address. A host that
 * is an IP address is its own address: this includes a host that ends in a
 * number, which the URL Standard of WHATWG reads as an IPv4 address (such as
 * 127.1). When such a host is not a valid IPv4 address, it has no address.
 */
final class MetadataAddress
{
    /**
     * @return string the address to connect to
     *
     * @throws InvalidClientMetadata
     */
    public static function checked(string $url, NameResolver $names, Deadline $deadline): string
    {
        return self::choose(self::resolve((string) parse_url($url, PHP_URL_HOST), $names, $deadline));
    }

    /**
     * The addresses of the host of a URL. An IPv6 address keeps no brackets.
     * A value that is not a host name (RFC 1035: labels of 1 to 63 letters,
     * digits and hyphens, 253 characters at most) has no address.
     *
     * @return list<string>
     *
     * @throws InvalidClientMetadata when the name servers give no final answer
     */
    public static function resolve(string $host, NameResolver $names, Deadline $deadline): array
    {
        $literal = trim($host, '[]');

        if (inet_pton($literal) !== false) {
            return [$literal];
        }

        if (preg_match('/(^|\.)([0-9]+|0x[0-9a-f]*)\.?$/i', $host) === 1) {
            $ipv4 = self::ipv4($host);

            return $ipv4 === null ? [] : [$ipv4];
        }

        $valid = strlen(rtrim($host, '.')) <= 253 && preg_match('/^([a-z0-9-]{1,63}\.)*[a-z0-9-]{1,63}\.?$/i', $host) === 1;

        return $valid ? $names->addresses($host, $deadline) : [];
    }

    /**
     * @param list<string> $addresses
     *
     * @return string the first address
     *
     * @throws InvalidClientMetadata when there is no address, or when an address is internal
     */
    public static function choose(array $addresses): string
    {
        if ($addresses === []) {
            throw InvalidClientMetadata::because('the host of the metadata URL has no address');
        }

        foreach ($addresses as $address) {
            if (InternalAddress::includes($address)) {
                throw InvalidClientMetadata::because('the host of the metadata URL has an internal address');
            }
        }

        return $addresses[0];
    }

    /**
     * The IPv4 parser of the URL Standard: 1 to 4 numbers, each one decimal,
     * octal (a first 0) or hexadecimal (a first 0x). The last number fills
     * the bytes that remain.
     */
    private static function ipv4(string $host): ?string
    {
        $parts = explode('.', str_ends_with($host, '.') ? substr($host, 0, -1) : $host);
        $numbers = [];

        foreach ($parts as $part) {
            if (preg_match('/^(0x[0-9a-f]*|0[0-7]*|[1-9][0-9]*)$/i', $part) !== 1) {
                return null;
            }

            $numbers[] = intval($part, 0);
        }

        return count($numbers) <= 4 ? self::ipv4Address($numbers) : null;
    }

    /**
     * @param non-empty-list<int> $numbers
     */
    private static function ipv4Address(array $numbers): ?string
    {
        $last = array_pop($numbers);
        $value = 0;

        foreach ($numbers as $number) {
            if ($number > 255) {
                return null;
            }

            $value = $value * 256 + $number;
        }

        $size = 256 ** (4 - count($numbers));

        return $last < $size ? implode('.', array_map(ord(...), str_split(pack('N', $value * $size + $last)))) : null;
    }
}
