<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

/**
 * The IPv4 address and port from which a test connects to the instance.
 */
final class ClientAddress
{
    private const string SOCKETS = '/proc/net/tcp';

    /**
     * Waits until no socket of the kernel uses the client address and port.
     * Port 0 is always free. Reads the socket table every 10 ms, for 1 s at
     * most.
     *
     * A PHP client socket has no SO_REUSEADDR: the so_reuseaddr option of
     * the socket context applies to servers only. While an earlier socket
     * uses the same address and port, bind() fails, and PHP only warns and
     * connects from 127.0.0.1 with another port. The socket of an earlier
     * connection stays in the LAST-ACK state until the server acknowledges
     * its close, and in the TIME-WAIT state for 60 s when the client closed
     * first.
     */
    public static function waitUntilFree(string $address): void
    {
        [$host, $port] = explode(':', $address, 2) + [1 => '0'];
        if ((int) $port === 0) {
            return;
        }

        $pattern = '/^ *\d+: ' . self::hexadecimal($host, (int) $port) . ' /m';

        foreach (array_pad([], 100, 10_000) as $microseconds) {
            if (preg_match($pattern, self::sockets()) !== 1) {
                return;
            }

            usleep($microseconds);
        }

        throw new BenchError(sprintf(
            'The client address %s is still in use after a wait of 1 s.',
            $address,
        ));
    }

    /**
     * The address as the socket table gives it: the bytes of the host in
     * the order of a little-endian machine, such as x86-64, then the port.
     */
    private static function hexadecimal(string $host, int $port): string
    {
        $bytes = array_reverse(array_map(intval(...), explode('.', $host)));

        return vsprintf('%02X%02X%02X%02X', $bytes) . sprintf(':%04X', $port);
    }

    /**
     * The IPv4 TCP sockets of the kernel, one line each: number, local
     * address, remote address, state and more.
     */
    private static function sockets(): string
    {
        $table = is_readable(self::SOCKETS)
            ? file_get_contents(self::SOCKETS)
            : false;

        return $table === false
            ? throw new BenchError('Cannot read ' . self::SOCKETS . '.')
            : $table;
    }
}
