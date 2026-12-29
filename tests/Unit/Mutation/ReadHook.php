<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Unit\Mutation;

use AllowDynamicProperties;
use Closure;

/**
 * The "file" stream wrapper of PHP with a hook: it changes a file at its second
 * read. A test uses it to change a file between two reads of it, without a
 * named pipe or a second process.
 *
 * PHP calls the methods of a stream wrapper by their names ("stream_open",
 * "url_stat", ...). __call receives them: a method with such a name does not
 * follow the camel case rule of the project. PHP also sets the "context"
 * property of the wrapper.
 */
#[AllowDynamicProperties]
final class ReadHook
{
    /** @var resource */
    private $handle;

    private static ?Closure $before = null;

    /**
     * Run a check and replace a file with other content at its second read.
     *
     * @param Closure(): list<string> $run
     *
     * @return list<string>
     */
    public static function rewriteAtSecondRead(
        string $file,
        string $content,
        Closure $run,
    ): array {
        $opens = 0;
        self::$before = static function (string $path) use (
            $file,
            $content,
            &$opens,
        ): void {
            $opens += $path === $file ? 1 : 0;
            if ($path === $file && $opens === 2) {
                file_put_contents($path, $content);
            }
        };
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);

        try {
            return $run();
        } finally {
            stream_wrapper_restore('file');
            self::$before = null;
        }
    }

    /**
     * @param list<string> $arguments
     *
     * @return array<int|string, int>|bool|int|string
     */
    public function __call(string $method, array $arguments): array|bool|int|string
    {
        return match ($method) {
            'stream_open' => $this->open($arguments[0], $arguments[1]),
            'stream_read' => fread($this->handle, max(1, (int) $arguments[0])),
            'stream_write' => fwrite($this->handle, $arguments[0]),
            'stream_eof' => feof($this->handle),
            'stream_stat' => fstat($this->handle),
            'stream_close' => fclose($this->handle),
            'url_stat' => $this->stat($arguments[0]),
            default => false,
        };
    }

    private function open(string $path, string $mode): bool
    {
        stream_wrapper_restore('file');

        try {
            $before = str_starts_with($mode, 'r') ? self::$before : null;
            if ($before instanceof Closure) {
                $before($path);
            }

            $handle = fopen($path, $mode);
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        }

        if ($handle === false) {
            return false;
        }

        $this->handle = $handle;

        return true;
    }

    /**
     * @return array<int|string, int>|false
     */
    private function stat(string $path): array|false
    {
        stream_wrapper_restore('file');

        try {
            return is_file($path) ? stat($path) : false;
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        }
    }
}
