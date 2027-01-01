<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\CimdServer;
use BookStackFullMcp\Tests\Http\Support\LogLines;
use PHPUnit\Framework\ExpectationFailedException;

/*
 * The HTTPS metadata server of the HTTP checks writes the log line of a
 * transfer after it closes the connection. The module can close the
 * connection first, and BookStack can answer before the server writes the
 * line. A test that expects a new line waits for it.
 */

/**
 * A transfer log with one line for each given transfer.
 *
 * @param list<array{path: string, complete: bool}> $transfers
 */
function cimdTransferLog(array $transfers): string
{
    $log = tempnam(sys_get_temp_dir(), 'bsfm-cimd-log-');
    assert(is_string($log));
    file_put_contents($log, implode('', array_map(cimdTransferLine(...), $transfers)));

    return $log;
}

/**
 * @param array{path: string, complete: bool} $transfer
 */
function cimdTransferLine(array $transfer): string
{
    return json_encode($transfer, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
}

/**
 * Let a doubled deadline (6 s) fail the time check. Stop an endless wait after 7 s.
 */
function cimdExpectMissingTransfer(string $log, int $offset): void
{
    $handler = pcntl_signal_get_handler(SIGALRM);
    if (! pcntl_signal(SIGALRM, static function (): never {
        throw new RuntimeException('The transfer wait did not stop within 7 s.');
    })) {
        throw new RuntimeException('Cannot set the transfer wait alarm.');
    }

    $async = pcntl_async_signals(true);
    pcntl_alarm(7);
    try {
        expect(fn (): array => CimdServer::lastTransfer($log, $offset, 'empty-coding.json'))
            ->toThrow(ExpectationFailedException::class, 'The metadata server has no transfer of empty-coding.json');
    } finally {
        pcntl_alarm(0);
        pcntl_async_signals($async);
        if (! pcntl_signal(SIGALRM, $handler)) {
            throw new RuntimeException('Cannot restore the signal handler.');
        }
    }
}

it('finds the last transfer of a document that the server logs 1 s after the start of the wait', function (): void {
    $log = cimdTransferLog([['path' => '/empty-coding.json', 'complete' => true], ['path' => '/client.json', 'complete' => true]]);
    $offset = (int) filesize($log);
    $late = ['path' => '/empty-coding.json', 'complete' => false];

    // Start the clock before the writer can start its one-second delay.
    $started = hrtime(true);
    $writer = proc_open(
        [PHP_BINARY, '-r', 'usleep(1_000_000); file_put_contents($argv[1], $argv[2], FILE_APPEND | LOCK_EX);', $log, cimdTransferLine($late)],
        [],
        $pipes,
    );
    assert(is_resource($writer));

    try {
        $found = CimdServer::lastTransfer($log, $offset, 'empty-coding.json');
        $elapsed = (hrtime(true) - $started) / 1_000_000_000;
    } finally {
        proc_close($writer);
        unlink($log);
    }

    expect($found)->toBe($late)
        ->and($elapsed)->toBeGreaterThanOrEqual(1.0)->toBeLessThan(2.0);
});

it('fails 3 s after the start of the wait when the log has no transfer of the document', function (): void {
    $log = cimdTransferLog([['path' => '/client.json', 'complete' => true]]);

    try {
        $started = hrtime(true);
        cimdExpectMissingTransfer($log, 0);
        $elapsed = (hrtime(true) - $started) / 1_000_000_000;
    } finally {
        unlink($log);
    }

    // Allow 1 s for scheduling delays. A CI runner took 3.308 s for this wait.
    expect($elapsed)->toBeGreaterThanOrEqual(3.0)->toBeLessThan(4.0);
});

it('does not take a transfer of the document before the start of the reading', function (): void {
    $log = cimdTransferLog([['path' => '/empty-coding.json', 'complete' => true]]);

    try {
        cimdExpectMissingTransfer($log, (int) filesize($log));
    } finally {
        unlink($log);
    }
});

it('returns the last lines read before the deadline when a transfer arrives too late', function (): void {
    $early = ['path' => '/client.json', 'complete' => true];
    $log = cimdTransferLog([$early]);
    $late = cimdTransferLine(['path' => '/empty-coding.json', 'complete' => false]);

    try {
        $lines = LogLines::when($log, 0, static function (array $lines) use ($log, $late): bool {
            if (count($lines) > 1) {
                return true;
            }

            usleep(3_000_000);
            file_put_contents($log, $late, FILE_APPEND);

            return false;
        });

        expect($lines)->toBe([trim(cimdTransferLine($early))]);
    } finally {
        unlink($log);
    }
});
