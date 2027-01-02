<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * Finds the IP addresses that the module must not read a client metadata
 * document from, for an origin that the administrator did not list.
 *
 * An IPv4 address is internal in the ranges of ipv4Ranges(). An IPv6 address
 * that holds an IPv4 address (IPv4-mapped, the NAT64 prefix 64:ff9b::/96 and
 * 6to4) is internal when this IPv4 address is. Any other IPv6 address is
 * internal outside the global unicast range 2000::/3, and in the ranges of
 * ipv6Ranges(). A value that is not an IP address is internal.
 */
final class InternalAddress
{
    public static function includes(string $address): bool
    {
        $bits = self::bits($address);

        return strlen($bits) === 32
            ? self::inRanges($bits, self::ipv4Ranges())
            : self::ipv6Includes($bits);
    }

    /**
     * A value that is not an IP address has no bits: it is outside 2000::/3.
     */
    private static function ipv6Includes(string $bits): bool
    {
        $ipv4 = self::embeddedIpv4($bits);

        if ($ipv4 !== null) {
            return self::inRanges($ipv4, self::ipv4Ranges());
        }

        return !str_starts_with($bits, '001') || self::inRanges($bits, self::ipv6Ranges());
    }

    /**
     * The bits of an IPv4-mapped, NAT64 or 6to4 address from its IPv4
     * address on. The IPv4 ranges compare only the first bits, so the bits
     * after the IPv4 address of a 6to4 address do not count.
     */
    private static function embeddedIpv4(string $bits): ?string
    {
        if (self::inRanges($bits, [['::ffff:0:0', 96], ['64:ff9b::', 96]])) {
            return substr($bits, 96);
        }

        return self::inRanges($bits, [['2002::', 16]]) ? substr($bits, 16) : null;
    }

    /**
     * Unspecified, private, shared, loopback, link local, IETF protocol
     * assignments, documentation, 6to4 relay anycast, benchmarking, and
     * 224.0.0.0/3: multicast, reserved and broadcast.
     *
     * @return list<array{string, int}>
     */
    private static function ipv4Ranges(): array
    {
        return [
            ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10],
            ['127.0.0.0', 8], ['169.254.0.0', 16], ['172.16.0.0', 12],
            ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24],
            ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24],
            ['203.0.113.0', 24], ['224.0.0.0', 3],
        ];
    }

    /**
     * The ranges of 2000::/3 that are not global: IETF protocol assignments
     * and documentation.
     *
     * @return list<array{string, int}>
     */
    private static function ipv6Ranges(): array
    {
        return [['2001::', 23], ['2001:db8::', 32], ['3fff::', 20]];
    }

    /**
     * @param list<array{string, int}> $ranges
     */
    private static function inRanges(string $bits, array $ranges): bool
    {
        foreach ($ranges as [$network, $length]) {
            if (substr($bits, 0, $length) === substr(self::bits($network), 0, $length)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The address as a string of "0" and "1" characters, empty for a value
     * that is not an IP address.
     */
    private static function bits(string $address): string
    {
        $binary = inet_pton($address);
        $bits = '';

        if ($binary !== false) {
            foreach (str_split($binary) as $byte) {
                $bits .= sprintf('%08b', ord($byte));
            }
        }

        return $bits;
    }
}
