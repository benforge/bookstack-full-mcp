<?php

declare(strict_types=1);

/**
 * Gives the verdict of each scenario of one profile from the output of
 * tests/Conformance/bin/run.sh, prints the table and adds it to the job
 * summary when GITHUB_STEP_SUMMARY is set.
 *
 * Usage: php tests/Conformance/bin/verdict.php <profile> <output folder>
 * Exit code: 0 when each scenario gives its expected verdict, 1 otherwise, 2 for a usage error.
 */

use BookStackFullMcp\Tests\Conformance\Reports;
use BookStackFullMcp\Tests\Conformance\Verdict;
use BookStackFullMcp\Tests\Conformance\VerdictTable;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

const LEGS = ['server' => 'server-', 'authorization' => 'authorization-server-'];

$arguments = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$profile = is_string($arguments[1] ?? null) ? $arguments[1] : '';
$folder = is_string($arguments[2] ?? null) ? $arguments[2] : '';
$profiles = json_decode((string) file_get_contents(dirname(__DIR__) . '/profiles.json'), true, flags: JSON_THROW_ON_ERROR);
$legs = is_array($profiles) && is_array($profiles[$profile] ?? null) ? $profiles[$profile] : null;

if ($legs === null || ! is_dir($folder)) {
    fwrite(STDERR, "Usage: verdict.php <profile of profiles.json> <output folder>\n");
    exit(2);
}

$rows = [];

foreach (LEGS as $leg => $prefix) {
    $decisions = is_array($legs[$leg] ?? null) ? $legs[$leg] : [];
    $listFile = sprintf('%s/%s.list', $folder, $leg);
    $codeFile = sprintf('%s/%s.codes', $folder, $leg);
    $listing = is_file($listFile) ? file_get_contents($listFile) : false;
    $codes = is_file($codeFile) ? file_get_contents($codeFile) : false;
    $rows[$leg] = Verdict::judge(
        $decisions,
        Reports::listed(is_string($listing) ? $listing : ''),
        Reports::results($folder . '/' . $leg, $prefix),
        Reports::codes(is_string($codes) ? $codes : ''),
        Reports::outputs($folder, $leg),
    );
}

$all = array_merge(...array_values($rows));
$failed = count(array_filter($all, static fn (array $row): bool => ! $row['ok']));
$totals = sprintf("\n%d scenarios, %d failed controls.\n", count($all), $failed);

echo VerdictTable::markdown($profile, $rows) . $totals;
$summary = getenv('GITHUB_STEP_SUMMARY');

if (is_string($summary) && $summary !== '') {
    file_put_contents($summary, VerdictTable::markdown($profile, $rows, public: true) . $totals, FILE_APPEND);
}

exit($failed === 0 && $all !== [] ? 0 : 1);
