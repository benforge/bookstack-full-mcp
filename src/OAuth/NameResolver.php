<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use Closure;

/**
 * Resolves a host name to its IPv4 and IPv6 addresses before a deadline,
 * with DNS queries over UDP to the name servers (RFC 1035).
 *
 * The module sends the A and AAAA queries together to each name server, in
 * the order of the list. Each server gets an equal part of the time that
 * remains. After a timeout, SERVFAIL, REFUSED or a network error, the next
 * server gets the query of each type without a final answer. NOERROR and
 * NXDOMAIN are final. Each answer goes through DnsQuery.
 *
 * The module does not read the hosts file, does not use the search list and
 * does not use the name service switch of the system: the host of a client
 * that the settings do not list must be a public name. A name that only a
 * local file knows has no address, and the module refuses it. An
 * administrator who needs such a name lists its origin in the settings
 * (client_metadata_origins): the module then does not check the address,
 * and libcurl resolves the name.
 */
final readonly class NameResolver
{
    /**
     * @param list<string>|null $servers the address and port of each name server, with an IPv6 address in brackets, or null for the name servers of /etc/resolv.conf
     */
    public function __construct(private ?array $servers = null) {}

    /**
     * @return list<string> the IPv4 addresses, then the IPv6 addresses
     *
     * @throws InvalidClientMetadata
     */
    public function addresses(string $name, Deadline $deadline): array
    {
        $servers = $this->servers ?? self::servers('/etc/resolv.conf');

        if ($servers === []) {
            throw InvalidClientMetadata::because('the module has no name server to resolve the host of the metadata URL');
        }

        $id = random_int(0, 0xFFFF);
        $queries = [1 => new DnsQuery(rtrim($name, '.'), 1, $id), 28 => new DnsQuery(rtrim($name, '.'), 28, $id ^ 1)];
        $answers = [];

        foreach ($servers as $index => $server) {
            $answers += self::ask($server, array_diff_key($queries, $answers), self::share($deadline, count($servers) - $index));

            if (count($answers) === 2) {
                return [...$answers[1], ...$answers[28]];
            }
        }

        throw InvalidClientMetadata::because($deadline->remaining() === 0
            ? 'the name resolution of the metadata URL takes longer than the response timeout'
            : 'the name servers give no answer for the host of the metadata URL');
    }

    /**
     * The name servers of a resolv.conf file (resolv.conf(5)), in its order,
     * on port 53. The module ignores a line that it cannot read.
     *
     * @return list<string>
     */
    public static function servers(string $path): array
    {
        $lines = is_file($path) && is_readable($path) ? file($path, FILE_IGNORE_NEW_LINES) : false;
        $servers = [];

        foreach ($lines === false ? [] : $lines as $line) {
            // The keyword starts the line.
            $address = preg_match('/^nameserver[ \t]+([^ \t]+)/', $line, $match) === 1 ? $match[1] : '';

            if (inet_pton($address) !== false) {
                $servers[] = (str_contains($address, ':') ? '[' . $address . ']' : $address) . ':53';
            }
        }

        return $servers;
    }

    /**
     * The deadline of the next name server: an equal part of the time that
     * remains, and the whole deadline for the last server.
     */
    private static function share(Deadline $deadline, int $servers): Deadline
    {
        return $servers === 1 ? $deadline : Deadline::in(intdiv($deadline->remaining(), $servers));
    }

    /**
     * Sends the queries to one name server and reads its answers until the
     * deadline. Without time that remains, the module opens no socket and
     * sends no query.
     *
     * @param array<int, DnsQuery> $queries by type
     *
     * @return array<int, list<string>> the addresses of each type with a final answer
     *
     * @throws InvalidClientMetadata
     */
    private static function ask(string $server, array $queries, Deadline $deadline): array
    {
        $socket = $deadline->remaining() === 0 ? false : self::quietly(static fn (): mixed => stream_socket_client('udp://' . $server));
        $answers = [];

        if (!is_resource($socket) || !self::send($socket, $queries)) {
            return $answers;
        }

        while ($queries !== [] && ($datagram = self::receive($socket, $deadline)) !== null) {
            $type = self::typeOf($datagram, $queries);
            $addresses = $queries[$type]->answer(new DnsReader($datagram));
            unset($queries[$type]);

            if ($addresses !== null) {
                $answers[$type] = $addresses;
            }
        }

        return $answers;
    }

    /**
     * @param resource $socket
     * @param array<int, DnsQuery> $queries
     */
    private static function send($socket, array $queries): bool
    {
        foreach ($queries as $query) {
            if (self::quietly(static fn (): mixed => fwrite($socket, $query->packet())) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * The next datagram of the server, or null at the deadline or after a
     * network error.
     *
     * @param resource $socket
     */
    private static function receive($socket, Deadline $deadline): ?string
    {
        do {
            $read = [$socket];
            $write = null;
            $except = null;
            $left = $deadline->remaining();
            // 0: the wait ended before the deadline, which the clock rounds to whole milliseconds.
            $ready = $left === 0 ? false : self::quietly(static fn (): mixed => stream_select($read, $write, $except, 0, $left * 1000));
        } while ($ready === 0);

        if ($ready !== 1) {
            return null;
        }

        $datagram = self::quietly(static fn (): mixed => stream_socket_recvfrom($socket, 65535));

        return is_string($datagram) ? $datagram : null;
    }

    /**
     * @param array<int, DnsQuery> $queries by type
     *
     * @return int the type of the query with the ID of the datagram
     *
     * @throws InvalidClientMetadata
     */
    private static function typeOf(string $datagram, array $queries): int
    {
        $id = (new DnsReader($datagram))->number(0);

        foreach ($queries as $type => $query) {
            if ($query->id === $id) {
                return $type;
            }
        }

        throw DnsReader::invalid();
    }

    /**
     * A network function of PHP gives false and a warning on an error, and
     * the error handler of Laravel turns the warning into an exception. For
     * the module, both mean that this name server cannot be used.
     *
     * @param Closure(): mixed $call
     */
    private static function quietly(Closure $call): mixed
    {
        return rescue($call, false, false);
    }
}
