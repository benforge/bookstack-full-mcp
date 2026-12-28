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
