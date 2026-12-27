<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\FileBytes;
use BookStackFullMcp\BookStack\FileTransferFailed;
use BookStackFullMcp\BookStack\FileUpload;
use Illuminate\Http\UploadedFile;

it('reads a client file argument with its name and its decoded bytes', function (): void {
    $upload = FileUpload::fromArgument(['name' => 'report.pdf', 'content_base64' => base64_encode('%PDF sample')]);

    expect($upload->name)->toBe('report.pdf')
        ->and($upload->content->bytes)->toBe('%PDF sample');
});

it('refuses a client file argument without a string name and content', function (mixed $argument): void {
    expect(fn (): FileUpload => FileUpload::fromArgument($argument))
        ->toThrow(FileTransferFailed::class, 'The file argument needs a name and a content_base64 string.');
})->with([
    'not an object' => ['report.pdf'],
    'no content' => [['name' => 'report.pdf']],
    'a content that is not a string' => [['name' => 'report.pdf', 'content_base64' => 12]],
    'a name that is not a string' => [['name' => null, 'content_base64' => '']],
]);

it('gives the call a private temporary file with the bytes and the name, then deletes it', function (): void {
    $bytes = random_bytes(2048);
    $seen = [];

    $result = FileUpload::withTemporaryFiles(
        ['file' => new FileUpload('notes.txt', FileBytes::fromBase64(base64_encode($bytes)))],
        static function (array $files) use (&$seen): string {
            $file = $files['file'];
            expect($file)->toBeInstanceOf(UploadedFile::class);
            $path = $file->getPathname();
            $seen = [
                'path' => $path,
                'bytes' => file_get_contents($path),
                'mode' => fileperms($path) & 0777,
                'name' => $file->getClientOriginalName(),
                'extension' => $file->getClientOriginalExtension(),
                'valid' => $file->isValid(),
            ];

            return 'done';
        },
    );

    expect($result)->toBe('done')
        ->and($seen['bytes'])->toBe($bytes)
        ->and($seen['mode'])->toBe(0600)
        ->and($seen['name'])->toBe('notes.txt')
        ->and($seen['extension'])->toBe('txt')
        ->and($seen['valid'])->toBeTrue()
        ->and(file_exists($seen['path']))->toBeFalse();
});

it('deletes the temporary files when the call fails', function (): void {
    $paths = [];
    $call = static function (array $files) use (&$paths): never {
        $paths = array_map(static fn (UploadedFile $file): string => $file->getPathname(), $files);
        expect(array_map(file_exists(...), $paths))->toBe(['first' => true, 'second' => true]);

        throw new RuntimeException('BookStack refused the file.');
    };

    expect(fn (): mixed => FileUpload::withTemporaryFiles([
        'first' => new FileUpload('a.txt', FileBytes::fromBase64(base64_encode('first'))),
        'second' => new FileUpload('b.txt', FileBytes::fromBase64(base64_encode('second'))),
    ], $call))->toThrow(RuntimeException::class, 'BookStack refused the file.')
        ->and(array_map(file_exists(...), $paths))->toBe(['first' => false, 'second' => false]);
});

it('calls without a temporary file when there is no upload', function (): void {
    expect(FileUpload::withTemporaryFiles([], static fn (array $files): array => $files))->toBe([]);
});
