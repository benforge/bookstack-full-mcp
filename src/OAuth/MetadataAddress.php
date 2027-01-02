<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * Checks the host of a metadata URL whose origin the administrator did not
 * list, before any connection.
 *
 * The module resolves a host name to its IPv4 addresses, with the resolver of
 * the system (the hosts file and DNS). It refuses the host when an address is
 * internal (InternalAddress). MetadataFetch then connects only to the chosen
 * address, so a second resolution cannot give another address. A host that is
 * an IP address is its own address.
 */
final class MetadataAddress
{
    /**
     * @return string the address to connect to
     *
     * @throws InvalidClientMetadata
     */
    public static function checked(string $url): string
    {
        return self::choose(self::resolve((string) parse_url($url, PHP_URL_HOST)));
    }

    /**
     * The addresses of the host of a URL. An IPv6 address keeps no brackets.
     * A value with a character that a host name cannot have, or with more
     * than 253 characters, has no address.
     *
     * @return list<string>
     */
    public static function resolve(string $host): array
    {
        $literal = trim($host, '[]');

        if (inet_pton($literal) !== false) {
            return [$literal];
        }

        // The resolver warns about a name longer than 255 characters.
        if (preg_match('/^[a-z0-9.-]{1,253}$/i', $host) !== 1) {
            return [];
        }

        $addresses = gethostbynamel($host);

        return $addresses === false ? [] : $addresses;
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
            throw InvalidClientMetadata::because('the host of the metadata URL has no IPv4 address');
        }

        foreach ($addresses as $address) {
            if (InternalAddress::includes($address)) {
                throw InvalidClientMetadata::because('the host of the metadata URL has an internal address');
            }
        }

        return $addresses[0];
    }
}
