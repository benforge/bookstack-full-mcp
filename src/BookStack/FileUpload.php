<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use Closure;
use Illuminate\Http\UploadedFile;

/**
 * A file that an MCP client sends to a native BookStack route: its name and
 * its bytes.
 */
final readonly class FileUpload
{
    public function __construct(public string $name, public FileBytes $content)
    {
    }

    /**
     * The file of a tool argument: {"name": ..., "content_base64": ...}.
     */
    public static function fromArgument(mixed $argument): self
    {
        $name = is_array($argument) ? ($argument['name'] ?? null) : null;
        $content = is_array($argument) ? ($argument['content_base64'] ?? null) : null;

        if (! is_string($name) || ! is_string($content)) {
            throw new FileTransferFailed('The file argument needs a name and a content_base64 string.');
        }

        return new self($name, FileBytes::fromBase64($content));
    }

    /**
     * Gives each upload to the call as an uploaded file in a private
     * temporary file. The files are deleted after the call, also when it fails.
     *
     * @template TResult
     *
     * @param array<string, self> $uploads
     * @param Closure(array<string, UploadedFile>): TResult $call
     *
     * @return TResult
     */
    public static function withTemporaryFiles(array $uploads, Closure $call): mixed
    {
        $handles = [];

        try {
            $files = [];

            foreach ($uploads as $key => $upload) {
                // tmpfile() makes a file that only this user can read, and deletes it on fclose().
                $handle = tmpfile();
                if ($handle === false) {
                    throw new FileTransferFailed('The MCP server cannot create a temporary file.');
                }

                $handles[] = $handle;
                $files[$key] = $upload->temporaryFile($handle);
            }

            return $call($files);
        } finally {
            foreach ($handles as $handle) {
                fclose($handle);
            }
        }
    }

    /**
     * @param resource $handle
     */
    private function temporaryFile($handle): UploadedFile
    {
        // PHP can give a short count without a notice, for example after an interrupted write.
        if (fwrite($handle, $this->content->bytes) !== strlen($this->content->bytes)) {
            throw new FileTransferFailed('The MCP server cannot write the temporary file.');
        }

        // PHP gives the path of each tmpfile() stream. Symfony refuses an empty path as a missing file.
        $path = stream_get_meta_data($handle)['uri'] ?? '';

        // The file did not come through a PHP upload, so it is a test file for Symfony.
        return new UploadedFile($path, $this->name, null, UPLOAD_ERR_OK, true);
    }
}
