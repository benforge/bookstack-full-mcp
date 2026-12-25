<?php

declare(strict_types=1);

/*
 * Check the report of one mutation batch for scripts/check-mutation.sh.
 *
 * Usage: php scripts/check-mutation-report.php <batch> <processes> <log>
 * Print each problem of the report and exit 1 if there is one.
 */

use BookStackFullMcp\Tests\Mutation\Report;

require __DIR__ . '/../vendor/autoload.php';

$argv ??= [];
[, $batch, $processes, $log] = array_pad(array_map(strval(...), $argv), 4, '');
$content = is_file($log) ? file_get_contents($log) : false;
$problems = (new Report($content === false ? '' : $content))->problems($batch, (int) $processes);
foreach ($problems as $problem) {
    echo $problem . PHP_EOL;
}

exit($problems === [] ? 0 : 1);
