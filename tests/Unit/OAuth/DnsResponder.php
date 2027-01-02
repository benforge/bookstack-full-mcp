<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Unit\OAuth;

use RuntimeException;

/**
 * A DNS server for the tests, on UDP. It answers each query with the answer
 * that the test chose for its name and type, as a real server does.
 *
 * An answer is an array with these optional keys: "records" (a list of
 * [owner, type, data]: an IP address for the types 1 and 28, a name for the
 * types 2 and 5), "authority" and "additional" (the records of these
 * sections, in the same form), "rcode" (0 by default), "truncated" (true
 * sets the TC bit), "delay" (milliseconds before the reply), "silent" (true:
 * no reply), "raw" (the bytes after the question, as hexadecimal, instead of
 * the records), "count", "nscount" and "arcount" (the record counts of the
 * header, instead of the counts of the records), and "strangerId" (true: the
 * reply has the ID of the query with its first bit changed).
 * A name and type without an answer get NXDOMAIN.
 *
 * The server writes its address, then the name and type of each query, one
 * line each, on its standard output.
 */
final class DnsResponder
{
    /** @var list<array{float, string, string}> */
    private array $later = [];

    /**
     * @param array<string, array<string, mixed>> $answers by "name type", with a lowercase name
     */
    public function __construct(private readonly array $answers) {}

    /**
     * @return never
     */
    public function listen(string $address): void
    {
        $socket = stream_socket_server('udp://' . $address, $code, $message, STREAM_SERVER_BIND);
        if ($socket === false) {
            throw new RuntimeException('Cannot listen: ' . $message);
        }

        echo stream_socket_get_name($socket, false), "\n";

        while (true) {
            $this->serve($socket);
        }
    }

    /**
     * @param resource $socket
     */
    private function serve($socket): void
    {
        $read = [$socket];
        $write = null;
        $except = null;
        $wait = $this->later === [] ? 1.0 : max(0.0, min(array_column($this->later, 0)) - microtime(true));

        if (stream_select($read, $write, $except, 0, (int) ($wait * 1_000_000)) === 1) {
            $query = stream_socket_recvfrom($socket, 512, 0, $peer);

            if (is_string($query) && is_string($peer)) {
                $this->receive($query, $peer);
            }
        }

        $kept = [];

        foreach ($this->later as $reply) {
            if ($reply[0] <= microtime(true)) {
                stream_socket_sendto($socket, $reply[2], 0, $reply[1]);
            } else {
                $kept[] = $reply;
            }
        }

        $this->later = $kept;
    }

    private function receive(string $query, string $peer): void
    {
        [$name, $type, $end] = self::question($query);
        echo $name, ' ', $type, "\n";
        $answer = $this->answers[strtolower($name) . ' ' . $type] ?? ['rcode' => 3];

        if (($answer['silent'] ?? false) !== true) {
            $delay = is_int($answer['delay'] ?? null) ? $answer['delay'] : 0;
            $this->later[] = [microtime(true) + $delay / 1000, $peer, self::reply(substr($query, 0, $end), $answer)];
        }
    }

    /**
     * @return array{string, int, int} the name, the type and the end of the question
     */
    private static function question(string $query): array
    {
        $labels = [];
        $offset = 12;

        while (($length = ord($query[$offset] ?? "\0")) !== 0) {
            $labels[] = substr($query, $offset + 1, $length);
            $offset += 1 + $length;
        }

        return [implode('.', $labels), ord($query[$offset + 1] ?? "\0") << 8 | ord($query[$offset + 2] ?? "\0"), $offset + 5];
    }

    /**
     * @param array<string, mixed> $answer
     */
    private static function reply(string $question, array $answer): string
    {
        $sections = array_map(static fn (string $key): array => is_array($answer[$key] ?? null) ? $answer[$key] : [], ['records', 'authority', 'additional']);
        $flags = 0x8180 | (($answer['truncated'] ?? false) === true ? 0x0200 : 0) | (is_int($answer['rcode'] ?? null) ? $answer['rcode'] : 0);
        $counts = array_map(static fn (string $key, array $records): int => is_int($answer[$key] ?? null) ? $answer[$key] : count($records), ['count', 'nscount', 'arcount'], $sections);
        $id = chr(ord($question[0]) ^ (($answer['strangerId'] ?? false) === true ? 0x80 : 0)) . $question[1];
        $head = $id . pack('n5', $flags, 1, ...$counts) . substr($question, 12);

        if (is_string($answer['raw'] ?? null)) {
            return $head . (string) hex2bin($answer['raw']);
        }

        return $head . implode('', array_map(self::record(...), array_merge(...$sections)));
    }

    /**
     * A record given as [owner, type, data].
     */
    private static function record(mixed $record): string
    {
        if (!is_array($record) || !is_string($record[0] ?? null) || !is_int($record[1] ?? null) || !is_string($record[2] ?? null)) {
            throw new RuntimeException('A record is [owner, type, data].');
        }

        [$owner, $type, $data] = [$record[0], $record[1], $record[2]];
        $data = in_array($type, [2, 5], true) ? self::name($data) : (string) inet_pton($data);

        return self::name($owner) . pack('nnNn', $type, 1, 60, strlen($data)) . $data;
    }

    public static function name(string $name): string
    {
        $encoded = '';

        foreach (explode('.', $name) as $label) {
            $encoded .= chr(strlen($label)) . $label;
        }

        return $encoded . "\0";
    }
}
