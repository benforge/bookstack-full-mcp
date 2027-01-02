<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Unit\OAuth;

use RuntimeException;

/**
 * Starts the DNS server of the tests (bin/dns-server.php) in a child
 * process, gives its address as a name server of the module, and stops it.
 */
final class DnsServer
{
    /**
     * @param resource $process
     * @param resource $output
     */
    private function __construct(private $process, private $output, public readonly string $endpoint) {}

    /**
     * @param array<string, array<string, mixed>> $answers by "name type", see DnsResponder
     */
    public static function start(array $answers, string $address = '127.0.0.1:0'): self
    {
        $command = [PHP_BINARY, __DIR__ . '/bin/dns-server.php', $address, json_encode($answers, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT)];
        $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
        $endpoint = is_resource($process) ? trim((string) fgets($pipes[1])) : '';

        if (!is_resource($process) || $endpoint === '') {
            throw new RuntimeException('Cannot start the DNS server of the tests.');
        }

        return new self($process, $pipes[1], $endpoint);
    }

    /**
     * The queries that the server got, as "name type".
     *
     * @return list<string>
     */
    public function queries(): array
    {
        stream_set_blocking($this->output, false);
        $lines = [];

        while (($line = fgets($this->output)) !== false) {
            $lines[] = trim($line);
        }

        return $lines;
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }
}
