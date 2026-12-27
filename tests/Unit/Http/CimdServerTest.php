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

it('finds the last transfer of a document that the server logs 1 s after the start of the wait', function (): void {
    $log = cimdTransferLog([['path' => '/empty-coding.json', 'complete' => true], ['path' => '/client.json', 'complete' => true]]);
    $offset = (int) filesize($log);
    $late = ['path' => '/empty-coding.json', 'complete' => false];

    $writer = proc_open(
        [PHP_BINARY, '-r', 'usleep(1_000_000); file_put_contents($argv[1], $argv[2], FILE_APPEND | LOCK_EX);', $log, cimdTransferLine($late)],
        [],
        $pipes,
    );
    assert(is_resource($writer));

    try {
        $started = microtime(true);
        $found = CimdServer::lastTransfer($log, $offset, 'empty-coding.json');
        $elapsed = microtime(true) - $started;
    } finally {
        proc_close($writer);
        unlink($log);
    }

    expect($found)->toBe($late)
        ->and($elapsed)->toBeGreaterThan(0.9)->toBeLessThan(1.5);
});

it('fails 3 s after the start of the wait when the log has no transfer of the document', function (): void {
    $log = cimdTransferLog([['path' => '/client.json', 'complete' => true]]);
    $started = microtime(true);

    try {
        expect(fn (): array => CimdServer::lastTransfer($log, 0, 'empty-coding.json'))
            ->toThrow(ExpectationFailedException::class, 'The metadata server has no transfer of empty-coding.json');
    } finally {
        unlink($log);
    }

    expect(microtime(true) - $started)->toBeGreaterThanOrEqual(3.0)->toBeLessThan(3.3);
});

it('does not take a transfer of the document before the start of the reading', function (): void {
    $log = cimdTransferLog([['path' => '/empty-coding.json', 'complete' => true]]);

    try {
        expect(fn (): array => CimdServer::lastTransfer($log, (int) filesize($log), 'empty-coding.json'))
            ->toThrow(ExpectationFailedException::class, 'The metadata server has no transfer of empty-coding.json');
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
