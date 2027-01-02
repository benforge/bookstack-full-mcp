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
     * A value that is not a valid host name has no address.
     *
     * @return list<string>
     */
    public static function resolve(string $host): array
    {
        $literal = trim($host, '[]');

        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            return [$literal];
        }

        if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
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
