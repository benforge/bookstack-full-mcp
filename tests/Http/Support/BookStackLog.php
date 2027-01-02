<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

final class BookStackLog
{
    public static function size(): int
    {
        return LogLines::size(self::path());
    }

    public static function serverEvents(string $address, int $logStart): string
    {
        // Only show connection events and the request method and path.
        // Query strings, fragments, headers and bodies can contain private data.
        $prefix = '~^(?:\[([1-9]\d*)\] )?\[[a-zA-Z0-9 :]+\] ' . preg_quote($address, '~') . ' ';
        $events = [];
        foreach (LogLines::after(self::path(), $logStart) as $line) {
            if (preg_match($prefix . '(Accepted|Closing)$~D', $line, $match) === 1) {
                $events[] = $line;
                if ($match[2] === 'Accepted' && $match[1] !== '') {
                    $events[] = self::worker((int) $match[1]);
                }
            } elseif (preg_match($prefix . '\[([A-Z]+)\] URI: (/[^?#\s]*)~', $line, $match) === 1) {
                $events[] = $match[2] . ' ' . $match[3];
            }
        }

        return $events !== [] ? implode(' | ', $events) : 'no matching connection events';
    }

    private static function worker(int $pid): string
    {
        // An exited worker can still have a PID until its parent reads its status.
        $state = exec(sprintf('ps -p %d -o state=', $pid), $output, $status);
        if ($status === 1 || $state === 'Z' || $state === 'X') {
            return "worker $pid exited";
        }

        return $status === 0 ? "worker $pid running" : "worker $pid";
    }

    private static function path(): string
    {
        return Fixtures::get()->runPath() . '/bookstack.log';
    }
}
