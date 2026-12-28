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
    $called = false;
    $failure = null;

    // With no free file descriptor, tmpfile() fails as on a host that has no
    // descriptor or temporary space left. The classes load before the limit.
    expect(class_exists(FileTransferFailed::class))->toBeTrue()
        ->and(posix_setrlimit(POSIX_RLIMIT_NOFILE, 0, fileUploadLimit($hard)))->toBeTrue();

    try {
        FileUpload::withTemporaryFiles(['file' => $upload], static function () use (&$called): void {
            $called = true;
        });
    } catch (FileTransferFailed $exception) {
        $failure = $exception->getMessage();
    } finally {
        $restored = posix_setrlimit(POSIX_RLIMIT_NOFILE, fileUploadLimit($soft), fileUploadLimit($hard));
    }

    expect($restored)->toBeTrue()
        ->and($failure)->toBe('The MCP server cannot create a temporary file.')
        ->and($called)->toBeFalse();
});

it('refuses the call when the temporary file gets only a part of the bytes', function (): void {
    $upload = new FileUpload('notes.txt', FileBytes::fromBase64(base64_encode(str_repeat('a', 2048))));
    $called = false;

    // Above the file size limit, write() stops at the limit and PHP gets a short count.
    [$failure, $levels] = fileUploadWithSizeLimit(1000, static fn (): array => fileUploadErrorLevels(static function () use ($upload, &$called): ?string {
        try {
            FileUpload::withTemporaryFiles(['file' => $upload], static function () use (&$called): void {
                $called = true;
            });
        } catch (FileTransferFailed $exception) {
            return $exception->getMessage();
        }

        return null;
    }));

    expect($levels)->toContain(E_NOTICE)
        ->and($failure)->toBe('The MCP server cannot write the temporary file.')
        ->and($called)->toBeFalse();
});

/**
 * The value of a resource limit that posix_getrlimit() gives, for posix_setrlimit().
 */
function fileUploadLimit(mixed $value): int
{
    return $value === 'unlimited' ? -1 : (is_int($value) ? $value : throw new RuntimeException('Unknown resource limit.'));
}

/**
 * Runs the call with a soft file size limit, then puts back the limit and the
 * SIGXFSZ handler. SIGXFSZ is ignored, else the kernel stops this process at
 * the limit.
 *
 * @template TResult
 *
 * @param Closure(): TResult $call
 *
 * @return TResult
 */
function fileUploadWithSizeLimit(int $bytes, Closure $call): mixed
{
    $limits = posix_getrlimit();
    $soft = fileUploadLimit($limits['soft filesize'] ?? null);
    $hard = fileUploadLimit($limits['hard filesize'] ?? null);
    $signal = pcntl_signal_get_handler(SIGXFSZ);
    if (!pcntl_signal(SIGXFSZ, SIG_IGN) || !posix_setrlimit(POSIX_RLIMIT_FSIZE, $bytes, $hard)) {
        throw new RuntimeException('The test cannot set the file size limit.');
    }

    try {
        return $call();
    } finally {
        if (!posix_setrlimit(POSIX_RLIMIT_FSIZE, $soft, $hard) || !pcntl_signal(SIGXFSZ, $signal)) {
            throw new RuntimeException('The test cannot put back the file size limit.');
        }
    }
}

/**
 * Runs the call and collects the level of each PHP error, as PHP does without
 * the error handler of the host: a PHP notice stops nothing.
 *
 * @template TResult
 *
 * @param Closure(): TResult $call
 *
 * @return array{TResult, list<int>}
 */
function fileUploadErrorLevels(Closure $call): array
{
    $levels = [];
    set_error_handler(static function (int $level) use (&$levels): bool {
        $levels[] = $level;

        return true;
    });

    try {
        $result = $call();
    } finally {
        restore_error_handler();
    }

    return [$result, $levels];
}
