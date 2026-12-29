<?php

declare(strict_types=1);

/*
 * Print the mutation batches with the given names, or all of them, for
 * scripts/check-mutation.sh. One line for each batch, with tab-separated
 * fields: name, route cache mode, minimum score and the
 * comma-separated source files. First refuse each problem of the manifest and
 * of the test suites in phpunit.mutation.xml (Batches::problems()): for
 * example a PHP file of a domain in no batch or in two batches, or a batch
 * without exactly one test suite that lists only files.
 */

use BookStackFullMcp\Tests\Mutation\Batches;

require __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);
$batches = Batches::load($root);
$problems = $batches->problems($root);
if ($problems !== []) {
    fwrite(STDERR, implode(PHP_EOL, $problems) . PHP_EOL);

    exit(1);
}

$argv ??= [];
$names = array_values(array_filter(array_slice($argv, 1), is_string(...)));
foreach ($batches->select($names) as $batch) {
    printf("%s\t%d\t%.2f\t%s\n", $batch->name, $batch->mode, $batch->min, implode(',', $batch->files));
}
