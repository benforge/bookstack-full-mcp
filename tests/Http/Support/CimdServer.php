<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

/**
 * The HTTPS server of the client metadata documents of the checks
 * (tests/Http/bin/cimd-server.php). It logs one JSON line for each request.
 */
final class CimdServer
{
    /**
     * The number of requests for a document since the start of the instance.
     */
    public static function reads(string $document): int
    {
        $file = Fixtures::get()->runPath() . '/cimd-transfers.jsonl';
        clearstatcache(true, $file);
        $log = is_file($file) ? (string) file_get_contents($file) : '';

        return substr_count($log, '"path":"/' . $document . '"');
    }
}
