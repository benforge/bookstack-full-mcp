<?php

declare(strict_types=1);

/*
 * Runs the DNS server of the tests (DnsResponder) on 127.0.0.1 or on ::1.
 *
 * Usage: php dns-server.php <address with port 0> <answers as JSON>
 */

use BookStackFullMcp\Tests\Unit\OAuth\DnsResponder;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$answers = json_decode($argv[2] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
if (!is_array($answers)) {
    throw new RuntimeException('The answers must be a JSON object.');
}

/** @var array<string, array<string, mixed>> $answers */
(new DnsResponder($answers))->listen($argv[1] ?? '127.0.0.1:0');
