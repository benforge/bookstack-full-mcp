<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\BenchError;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Http;
use BookStackFullMcp\Tests\Http\Support\LogLines;

it('reports an empty HTTP response when the server closes the connection', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    if ($server === false) {
        throw new RuntimeException('Cannot start the test server.');
    }

    try {
        $url = 'http://' . stream_socket_get_name($server, false);
        $close = static function () use ($server): void {
            $client = stream_socket_accept($server, 1);
            if ($client === false) {
                throw new RuntimeException('Cannot accept the test request.');
            }

            stream_get_line($client, 4096, "\r\n\r\n");
            fclose($client);
        };

        expect(fn () => Http::parallel([['GET', $url, [], null]], beforeRead: $close))
            ->toThrow(RuntimeException::class, 'Empty HTTP response');
    } finally {
        fclose($server);
    }
});

/**
 * A loopback client address with a free port. A test that connects twice from
 * it makes two connections with the same address in the BookStack log.
 */
function reusedClientAddress(): string
{
    $address = sprintf('127.%d.%d.%d', random_int(1, 254), random_int(0, 255), random_int(1, 254));
    $probe = stream_socket_server('tcp://' . $address . ':0');
    if ($probe === false) {
        throw new RuntimeException('Cannot find a free client port.');
    }

    $name = (string) stream_socket_get_name($probe, false);
    fclose($probe);

    return $name;
}

/**
 * @return resource
 */
function connectFrom(string $clientAddress)
{
    return Http::connect(substr(Fixtures::get()->baseUrl(), strlen('http://')), $clientAddress);
}

function bookStackLog(): string
{
    return Fixtures::get()->runPath() . '/bookstack.log';
}

/**
 * The worker holds the connection until the test closes its input.
 *
 * @return array{resource, resource, resource}
 */
function silentWorker(): array
{
    $code = <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($server, false), "\n";
        $client = stream_socket_accept($server, 5, $address);
        $date = date('[D M j H:i:s Y]');
        $accepted = sprintf('[%d] %s %s Accepted', getmypid(), $date, $address);
        [$method, $uri] = explode(' ', fgets($client));
        $request = "$date $address [$method] URI: $uri";
        file_put_contents($argv[1], "$accepted\n$request\n", FILE_APPEND);
        fgets(STDIN);
        PHP;
    $worker = proc_open([PHP_BINARY, '-r', $code, bookStackLog()], [['pipe', 'r'], ['pipe', 'w']], $pipes);
    if ($worker === false || ! is_resource($pipes[0] ?? null) || ! is_resource($pipes[1] ?? null)) {
        throw new RuntimeException('Cannot start the test worker.');
    }

    $socket = Http::connect(trim((string) fgets($pipes[1])), '127.0.0.1:0');
    fclose($pipes[1]);

    return [$worker, $pipes[0], $socket];
}

it('reports the worker state and only the request method and path for the failed connection', function (string $state, string $reason, string $target): void {
    // The BookStack server keeps its log open at its own write position.
    $log = bookStackLog();
    rename($log, $log . '.original');
    try {
        checkSilentWorker($state, $reason, $target);
    } finally {
        rename($log . '.original', $log);
    }
})->with([
    ['exited', 'Empty HTTP response', '/mcp?private#private'],
    ['running', 'HTTP read timed out', '/mcp#private'],
]);

function checkSilentWorker(string $state, string $reason, string $target): void
{
    [$worker, $input, $socket] = silentWorker();
    try {
        $pid = proc_get_status($worker)['pid'];
        $address = (string) stream_socket_get_name($socket, false);
        fwrite($socket, "POST $target HTTP/1.1\r\n\r\n");
        LogLines::withText(bookStackLog(), Http::logStart($socket), "$address [POST] URI:");
        $date = '[Sat Jan 2 10:00:00 2027]';
        $other = sprintf('[%d] %s 127.0.0.1:1 Accepted', getmypid(), $date);
        file_put_contents(bookStackLog(), "$other\n$date 127.0.0.1:1 [GET] URI: /other\n$date $address X-Private: private\n$date $address private body\n", FILE_APPEND);
        if ($state === 'exited') {
            fclose($input);
            expect(proc_close($worker))->toBe(0);
        }

        stream_set_timeout($socket, 0, 100_000);
        expect(fn () => Http::readBytes($socket))->toThrow(function (RuntimeException $error) use ($pid, $reason, $state): void {
            expect($error->getMessage())->toContain($reason, "worker $pid $state", 'POST /mcp');
            expect($error->getMessage())->not->toContain('private');
            expect($error->getMessage())->not->toContain('/other');
            expect($error->getMessage())->not->toContain('127.0.0.1:1 ');
        });
    } finally {
        if (is_resource($worker)) {
            fclose($input);
            proc_close($worker);
        }
    }
}

/**
 * Sends one complete request from the client address, reads the response and
 * waits until the log has the Closing event of the connection.
 */
function finishedConnection(string $clientAddress): void
{
    $socket = connectFrom($clientAddress);
    fwrite($socket, "GET / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
    stream_get_contents($socket);
    fclose($socket);

    $closing = $clientAddress . ' Closing';
    $lines = LogLines::when(bookStackLog(), 0, static fn (array $lines): bool => str_contains(implode("\n", $lines), $closing));
    expect(implode("\n", $lines))->toContain($closing);
}

/**
 * Opens a connection from the client address and leaves its headers open, so
 * that the server waits for the rest of the request. Waits until the log shows
 * the new connection, else fails with a bench error that names the wait. Reads
 * the log from its position before the connection: an earlier connection from
 * the same address stays out.
 *
 * @return array{resource, list<string>} the socket and the lines that the log got
 */
function stalledConnection(string $clientAddress): array
{
    $socket = connectFrom($clientAddress);
    fwrite($socket, "GET / HTTP/1.1\r\n");
    $lines = LogLines::withText(bookStackLog(), Http::logStart($socket), $clientAddress . ' Accepted');
    stream_set_timeout($socket, 0, 100_000);

    return [$socket, $lines];
}

it('reports a read timeout with the connection event from the BookStack log', function (): void {
    $address = reusedClientAddress();
    finishedConnection($address);
    [$socket, $lines] = stalledConnection($address);
    $events = array_filter($lines, static fn (string $line): bool => str_ends_with($line, $address . ' Accepted'));
    expect($events)->toHaveCount(1);

    // The server can log Closing as soon as the client closes the socket.
    $event = (string) end($events);
    if (preg_match('/^\[(\d+)\]/', $event, $matches) !== 1) {
        throw new RuntimeException('The Accepted event has no worker ID.');
    }

    $prefix = sprintf('HTTP read timed out (0 bytes, client %s). BookStack log: %s | worker %s running', $address, $event, $matches[1]);
    expect(fn () => Http::readBytes($socket))->toThrow(function (RuntimeException $error) use ($prefix, $address): void {
        expect($error->getMessage())->toMatch('/^' . preg_quote($prefix, '/') . '(?: \| [^|]+ ' . preg_quote($address, '/') . ' Closing)?$/D');
    });
});

it('does not report the events of an earlier connection from the same client address', function (): void {
    $address = reusedClientAddress();
    finishedConnection($address);
    [$socket] = stalledConnection($address);

    expect(fn () => Http::readBytes($socket))->toThrow(function (RuntimeException $error) use ($address): void {
        expect(substr_count($error->getMessage(), $address . ' Accepted'))->toBe(1);
        expect(substr_count($error->getMessage(), $address . ' Closing'))->toBeLessThanOrEqual(1);
    });
});

it('refuses to connect from another address when an earlier socket still uses the client address', function (): void {
    $address = reusedClientAddress();
    $earlier = connectFrom($address);

    try {
        expect(static fn () => connectFrom($address))
            ->toThrow(BenchError::class, sprintf('The client address %s is still in use after a wait of 1 s.', $address));
    } finally {
        fclose($earlier);
    }
});

/**
 * Stops the PHP server of the instance and its workers, so that no process
 * accepts a connection or writes to the log. Runs the callback, then lets the
 * server go on, also when the callback fails.
 */
function withStoppedServer(callable $callback): void
{
    $server = trim((string) file_get_contents(Fixtures::get()->runPath() . '/bookstack.pid'));
    $children = (string) file_get_contents(sprintf('/proc/%s/task/%1$s/children', $server));
    // No process ID 0: posix_kill() would stop the process group of Pest.
    $processes = array_filter(array_map(intval(...), explode(' ', $server . ' ' . $children)), static fn (int $process): bool => $process > 0);
    foreach ($processes as $process) {
        posix_kill($process, SIGSTOP);
    }

    try {
        $callback();
    } finally {
        foreach ($processes as $process) {
            posix_kill($process, SIGCONT);
        }
    }
}

it('names the wait when the BookStack log does not get the Accepted event in time', function (): void {
    $address = reusedClientAddress();
    finishedConnection($address);

    withStoppedServer(static function () use ($address): void {
        expect(static fn (): array => stalledConnection($address))
            ->toThrow(BenchError::class, sprintf('No line with "%s Accepted" in %s after a wait of 3 s.', $address, bookStackLog()));
    });
});
