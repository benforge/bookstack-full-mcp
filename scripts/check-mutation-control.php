<?php

declare(strict_types=1);

/*
 * The control run of one mutation batch, for scripts/check-mutation.sh.
 *
 * Usage: php scripts/check-mutation-control.php plan <records>
 *        php scripts/check-mutation-control.php verify <batch> <records>
 * <records> is the folder with the records of the mutant processes of the batch.
 * "plan" prints one line for each slot that has a killing test, with a tab between
 * the slot and the --filter pattern of its tests, and saves the plan in the
 * folder. "verify" checks the control runs against the saved plan: it prints each problem
 * of the control runs and exits with 1 if there is one. Both exit with 1 when the
 * folder or a record is unreadable, and with 2 for a wrong command.
 */

use BookStackFullMcp\Tests\Mutation\Control;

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

try {
    $control = new Control($records, dirname(__DIR__));
    if ($command === 'plan') {
        $control->save();
    }

    $lines = $command === 'plan'
        ? array_map(
            static fn (int $slot, string $filter): string => "{$slot}\t{$filter}",
            array_keys($control->filters()),
            $control->filters(),
        )
        : $control->problems($first);
} catch (UnexpectedValueException $unreadable) {
    fwrite(STDERR, "The mutation record {$unreadable->getMessage()} is unreadable.\n");
    exit(1);
}

foreach ($lines as $line) {
    echo $line . PHP_EOL;
}

exit($command === 'verify' && $lines !== [] ? 1 : 0);
