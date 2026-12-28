<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\FileBytes;
use BookStackFullMcp\BookStack\FileTransferFailed;
use BookStackFullMcp\BookStack\FileUpload;

it('refuses the call when the server cannot create a temporary file', function (): void {
    $upload = new FileUpload('notes.txt', FileBytes::fromBase64(base64_encode('notes')));
    $limits = posix_getrlimit();
    $soft = $limits['soft openfiles'] ?? null;
    $hard = $limits['hard openfiles'] ?? null;
    $limit = static fn (mixed $value): int => $value === 'unlimited' ? -1 : (is_int($value) ? $value : throw new RuntimeException('Unknown open file limit.'));
    $called = false;
    $failure = null;

    // With no free file descriptor, tmpfile() fails as on a host that has no
    // descriptor or temporary space left. The classes load before the limit.
    expect(class_exists(FileTransferFailed::class))->toBeTrue()
        ->and(posix_setrlimit(POSIX_RLIMIT_NOFILE, 0, $limit($hard)))->toBeTrue();

    try {
        FileUpload::withTemporaryFiles(['file' => $upload], static function () use (&$called): void {
            $called = true;
        });
    } catch (FileTransferFailed $exception) {
        $failure = $exception->getMessage();
    } finally {
        $restored = posix_setrlimit(POSIX_RLIMIT_NOFILE, $limit($soft), $limit($hard));
    }

    expect($restored)->toBeTrue()
        ->and($failure)->toBe('The MCP server cannot create a temporary file.')
        ->and($called)->toBeFalse();
});

it('refuses the call when the temporary file gets only a part of the bytes', function (): void {
    $upload = new FileUpload('notes.txt', FileBytes::fromBase64(base64_encode(str_repeat('a', 2048))));
    $limits = posix_getrlimit();
    $hard = $limits['hard filesize'] ?? null;
    $limit = static fn (mixed $value): int => $value === 'unlimited' ? -1 : (is_int($value) ? $value : throw new RuntimeException('Unknown file size limit.'));
    $soft = $limit($limits['soft filesize'] ?? null);
    $signal = pcntl_signal_get_handler(SIGXFSZ);
    $called = false;
    $failure = null;
    $levels = [];

    // Above the file size limit, write() stops at the limit and PHP gets a
    // short count. SIGXFSZ is ignored, else the kernel stops this process.
    // Without the error handler of the host, the notice of PHP stops nothing.
    expect(pcntl_signal(SIGXFSZ, SIG_IGN))->toBeTrue()
        ->and(posix_setrlimit(POSIX_RLIMIT_FSIZE, 1000, $limit($hard)))->toBeTrue();
    set_error_handler(static function (int $level) use (&$levels): bool {
        $levels[] = $level;

        return true;
    });

    try {
        FileUpload::withTemporaryFiles(['file' => $upload], static function () use (&$called): void {
            $called = true;
        });
    } catch (FileTransferFailed $exception) {
        $failure = $exception->getMessage();
    } finally {
        restore_error_handler();
        $restored = posix_setrlimit(POSIX_RLIMIT_FSIZE, $soft, $limit($hard)) && pcntl_signal(SIGXFSZ, $signal);
    }

    expect($restored)->toBeTrue()
        ->and($levels)->toContain(E_NOTICE)
        ->and($failure)->toBe('The MCP server cannot write the temporary file.')
        ->and($called)->toBeFalse();
});
