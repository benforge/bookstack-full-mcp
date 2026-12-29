<?php

declare(strict_types=1);

/*
 * The control run of one mutation batch, for scripts/check-mutation.sh.
 *
 * Usage: php scripts/check-mutation-control.php plan <records>
 *        php scripts/check-mutation-control.php verify <batch> <records>
 * <records> is the folder with the records of the mutant processes of the batch.
 * scripts/check-mutation-report.php saves the plan of the control run in this
 * folder when it accepts the report. "plan" does not read the records again: it
 * prints one line for each slot that has a killing test, with a tab between the
 * slot and the --filter pattern of its tests. "verify" checks the control runs
 * against the saved plan: it prints each problem of the control runs and exits
 * with 1 if there is one. "plan" exits with 1 when the plan is missing or
 * unreadable, and both exit with 2 for a wrong command.
 */

use BookStackFullMcp\Tests\Mutation\Control;
use BookStackFullMcp\Tests\Mutation\Plan;

require __DIR__ . '/../vendor/autoload.php';

$argv ??= [];
[, $command, $first, $second] = array_pad(array_map(strval(...), $argv), 4, '');
$records = $command === 'plan' ? $first : $second;
if (! in_array($command, ['plan', 'verify'], true) || $records === '') {
    fwrite(STDERR, "Usage: check-mutation-control.php plan <records> | verify <batch> <records>\n");
    exit(2);
}

if (! is_dir($records)) {
    fwrite(STDERR, "Missing mutation records folder.\n");
    exit(1);
}

if ($command === 'plan') {
    $plan = Plan::load($records);
    if ($plan === null) {
        fwrite(STDERR, 'The plan of the control run is missing or unreadable (' . Plan::FILE . ").\n");
        exit(1);
    }

    foreach ($plan->filters() as $slot => $filter) {
        echo "{$slot}\t{$filter}" . PHP_EOL;
    }

    exit(0);
}

$problems = (new Control($records, dirname(__DIR__)))->problems($first);
foreach ($problems as $problem) {
    echo $problem . PHP_EOL;
}

exit($problems === [] ? 0 : 1);
