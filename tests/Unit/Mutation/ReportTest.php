<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Mutation\Report;

/*
 * scripts/check-mutation.sh gives the report of each batch to
 * scripts/check-mutation-report.php. These tests use the summary lines that
 * pest-plugin-mutate prints with --colors=never.
 */

function mutationReport(string $mutations, int $processes = 2): string
{
    return implode(PHP_EOL, [
        '  Mutating application files...',
        '  9 Mutations for 1 Files created',
        '',
        "  Mutations: $mutations",
        '  Score:     66.67%',
        '  Duration:  20.42s',
        "  Parallel:  $processes processes",
        '',
    ]);
}

it('accepts a complete report', function (): void {
    expect((new Report(mutationReport('3 untested, 6 tested')))->problems('oauth-schema', 2, 66.66))->toBe([]);
});

it('compares the truncated score with the batch minimum', function (float $minimum, string $problem): void {
    // Pest displays 66.67% for six tested mutants out of nine.
    $report = new Report(mutationReport('1 untested, 2 uncovered, 6 tested'));

    expect($report->problems('example', 2, $minimum))->toBe([$problem]);
})->with([
    'one hundredth above' => [66.65, 'Batch example scored 66.66%. Raise min from 66.65 to 66.66 in tests/Mutation/batches.json.'],
    'one hundredth below' => [66.67, 'Batch example scored 66.66% below the minimum of 66.67%.'],
]);

it('accepts an exact minimum without losing a hundredth', function (): void {
    // A float ratio gives 56.99 for 57 tested mutants out of 100.
    expect((new Report(mutationReport('43 untested, 57 tested')))->problems('example', 2, 57.0))->toBe([]);
});

it('refuses unreliable mutant counts', function (string $counts): void {
    expect((new Report(mutationReport($counts)))->problems('example', 2, 100.0))
        ->toBe(['Invalid mutation counts for batch example.']);
})->with(['0 tested', '3 unknown, 6 tested', '3 pending, 6 tested']);

it('refuses a report without its summary', function (string $log): void {
    expect((new Report($log))->problems('oauth-schema', 2, 66.66))
        ->toBe(['The mutation report of batch oauth-schema is missing.']);
})->with([
    'empty log' => '',
    'no mutations line' => str_replace('  Mutations: ', '  Mutation: ', mutationReport('6 tested')),
    'no score line' => str_replace('  Score: ', '  Scores: ', mutationReport('6 tested')),
    'other process count' => mutationReport('6 tested', 1),
]);

it('refuses a batch with a timed-out mutant', function (string $mutations, string $problem): void {
    expect((new Report(mutationReport($mutations)))->problems('oauth-schema', 2, 66.66))->toBe([$problem]);
})->with([
    'probe of a sleep' => ['3 uncovered, 4 timeout, 2 tested', 'Mutants that timed out in batch oauth-schema: 4.'],
    'one timeout' => ['1 untested, 1 timeout, 7 tested', 'Mutants that timed out in batch oauth-schema: 1.'],
]);

it('checks the report file of a batch', function (string $log, int $status, string $output): void {
    $file = tempnam(sys_get_temp_dir(), 'bsfm-report-');
    file_put_contents($file, $log);
    $command = sprintf('%s scripts/check-mutation-report.php oauth-schema 2 %s 66.66', PHP_BINARY, escapeshellarg($file));
    exec($command . ' 2>&1', $lines, $code);
    unlink($file);

    expect($code)->toBe($status)
        ->and(implode(PHP_EOL, $lines))->toBe($output);
})->with([
    'complete' => [mutationReport('3 untested, 6 tested'), 0, ''],
    'raise' => [mutationReport('9 tested'), 1, 'Batch oauth-schema scored 100.00%. Raise min from 66.66 to 100.00 in tests/Mutation/batches.json.'],
    'below' => [mutationReport('4 uncovered, 5 tested'), 1, 'Batch oauth-schema scored 55.55% below the minimum of 66.66%.'],
    'missing' => ['', 1, 'The mutation report of batch oauth-schema is missing.'],
    'timeout' => [mutationReport('3 uncovered, 4 timeout, 2 tested'), 1, 'Mutants that timed out in batch oauth-schema: 4.'],
]);
