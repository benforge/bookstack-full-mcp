<?php

declare(strict_types=1);

/*
 * Check the report of one mutation batch for scripts/check-mutation.sh.
 *
 * Usage: php scripts/check-mutation-report.php <batch> <processes> <log> <minimum> <records>
 * <records> is the folder with the records of the mutant processes of the batch.
 * Print each problem of the report and exit 1 if there is one. An accepted report
 * saves the plan of the control run in the folder.
 */

use BookStackFullMcp\Tests\Mutation\Report;

require __DIR__ . '/../vendor/autoload.php';

$argv ??= [];
[, $batch, $processes, $log, $minimum, $records] = array_pad(array_map(strval(...), $argv), 6, '');
if (! is_numeric($minimum)) {
    fwrite(STDERR, "Missing or invalid batch minimum.\n");
    exit(1);
}
if (! is_dir($records)) {
    fwrite(STDERR, "Missing mutation records folder.\n");
    exit(1);
}
$content = is_file($log) ? file_get_contents($log) : false;
$report = new Report($content === false ? '' : $content, $records, dirname(__DIR__));
$problems = $report->problems($batch, (int) $processes, (float) $minimum);
foreach ($problems as $problem) {
    echo $problem . PHP_EOL;
}

$output = getenv('BADGE_MUTATION');
if ($problems === [] && is_string($output) && file_put_contents($output, json_encode($report->badgeCounts(), JSON_THROW_ON_ERROR)) === false) {
    throw new RuntimeException('Cannot write the mutant counts.');
}

exit($problems === [] ? 0 : 1);
