<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Conformance;

use JsonException;

/**
 * Gives one verdict for each scenario of the official MCP conformance suite in
 * one profile, from the decisions of tests/Conformance/profiles.json.
 *
 * A required scenario must give its expected verdict: "passed" when at least
 * one check passes and no check fails, "skipped" when no check passes and no
 * check fails. A missing result, a failed check that is not ignored, an ignored
 * check that passes, and a scenario without a decision make the control fail.
 *
 * The suite 0.2.0 exits with code 1 when a check of the scenario fails, and
 * with code 0 when no check fails. Another exit code, or an exit code that
 * does not agree with the report, means that the run did not complete. Then
 * the control fails, also when the report seems valid.
 *
 * @phpstan-type Check array<array-key, mixed>
 * @phpstan-type Row array{scenario: string, verdict: string, ok: bool, detail: string}
 */
final class Verdict
{
    public const string PASSED = 'passed';

    public const string SKIPPED = 'skipped';

    public const string FAILED = 'failed';

    public const string MISSING = 'missing';

    public const string NOT_APPLICABLE = 'not applicable';

    public const string UNCLASSIFIED = 'unclassified';

    public const string UNKNOWN = 'unknown';

    private const array EXPECTED = ['pass' => self::PASSED, 'skip' => self::SKIPPED];

    /**
     * Reads the scenario names from the output of "conformance list".
     *
     * @return list<string>
     */
    public static function listed(string $output): array
    {
        preg_match_all('/^  - (\S+) \[/m', $output, $matches);

        return $matches[1];
    }

    /**
     * Reads the exit code of each scenario that the runner recorded, one
     * "<scenario> <code>" per line.
     *
     * @return array<string, int>
     */
    public static function codes(string $output): array
    {
        preg_match_all('/^(\S+) (\d+)$/m', $output, $matches, PREG_SET_ORDER);
        $codes = [];

        foreach ($matches as $match) {
            $codes[$match[1]] = (int) $match[2];
        }

        return $codes;
    }

    /**
     * Reads the checks of each scenario from the output folder of the suite.
     * Each scenario has the folder <prefix><scenario>-<timestamp> with checks.json.
     *
     * @return array<string, list<Check>>
     *
     * @throws JsonException
     */
    public static function results(string $folder, string $prefix): array
    {
        $results = [];
        $pattern = '/^' . preg_quote($prefix, '/') . '(.+)-\d{4}-\d{2}-\d{2}T\d{2}-\d{2}-\d{2}-\d{3}Z$/';

        $files = glob($folder . '/*/checks.json');

        foreach ($files === false ? [] : $files as $file) {
            if (preg_match($pattern, basename(dirname($file)), $match) !== 1) {
                continue;
            }

            $checks = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            $results[$match[1]] = is_array($checks) ? array_values(array_filter($checks, is_array(...))) : [];
        }

        ksort($results);

        return $results;
    }

    /**
     * @param array<array-key, mixed> $leg The decisions for one leg of one profile.
     * @param list<string> $listed The scenarios that the suite lists for the profile.
     * @param array<string, list<Check>> $results
     * @param array<string, int> $codes The exit codes of the suite for each scenario that ran.
     * @return list<Row>
     */
    public static function judge(array $leg, array $listed, array $results, array $codes): array
    {
        $run = is_array($leg['run'] ?? null) ? $leg['run'] : [];
        $notApplicable = is_array($leg['not_applicable'] ?? null) ? $leg['not_applicable'] : [];
        $rows = [];

        foreach ($listed as $scenario) {
            $checks = $results[$scenario] ?? null;

            if (is_array($run[$scenario] ?? null)) {
                $rows[] = self::required($scenario, $run[$scenario], $checks, $codes[$scenario] ?? null);
            } elseif (is_string($notApplicable[$scenario] ?? null)) {
                $rows[] = self::row($scenario, self::NOT_APPLICABLE, true, $notApplicable[$scenario] . self::raw($checks));
            } else {
                $rows[] = self::row($scenario, self::UNCLASSIFIED, false, 'The suite lists this scenario. Decide it in tests/Conformance/profiles.json.');
            }
        }

        foreach (array_diff(array_map(strval(...), [...array_keys($run), ...array_keys($notApplicable)]), $listed) as $scenario) {
            $rows[] = self::row($scenario, self::UNKNOWN, false, 'The suite does not list this scenario for the profile. Remove the decision.');
        }

        return $rows;
    }

    /**
     * @param array<string, list<Row>> $legs
     */
    public static function markdown(string $profile, array $legs): string
    {
        $lines = [
            '### MCP conformance ' . $profile,
            '',
            '| Leg | Scenario | Verdict | Control | Detail |',
            '| --- | --- | --- | --- | --- |',
        ];

        foreach ($legs as $leg => $rows) {
            foreach ($rows as $row) {
                $lines[] = sprintf(
                    '| %s | %s | %s | %s | %s |',
                    $leg,
                    $row['scenario'],
                    $row['verdict'],
                    $row['ok'] ? 'ok' : 'FAIL',
                    str_replace(['|', "\n"], ['\|', ' '], $row['detail']),
                );
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<array-key, mixed> $entry
     * @param list<Check>|null $checks
     * @return Row
     */
    private static function required(string $scenario, array $entry, ?array $checks, ?int $code): array
    {
        $expected = self::EXPECTED[is_string($entry['expect'] ?? null) ? $entry['expect'] : ''] ?? self::PASSED;
        $ignore = is_array($entry['ignore'] ?? null) ? $entry['ignore'] : [];
        $exit = $code === null ? 'The runner recorded no exit code.' : sprintf('Suite exit code %d.', $code);

        if ($checks === null || $checks === []) {
            return self::row($scenario, self::MISSING, false, $exit . ' The suite gave no checks for this scenario.');
        }

        $failed = [];
        $stale = [];
        $ignored = [];
        $count = ['SUCCESS' => 0, 'WARNING' => 0];

        foreach ($checks as $check) {
            $id = is_string($check['id'] ?? null) ? $check['id'] : '?';
            $status = is_string($check['status'] ?? null) ? $check['status'] : '?';
            $reason = $ignore[$id] ?? null;

            if (is_string($reason) && $status === 'SUCCESS') {
                $stale[$id] = $id;
            } elseif (is_string($reason) && $status === 'FAILURE') {
                $ignored[$id] = sprintf('%s (%s)', $id, $reason);
            } elseif ($status === 'FAILURE') {
                $failed[$id] = $id;
            } elseif (isset($count[$status])) {
                ++$count[$status];
            }
        }

        $problems = [];
        $failures = count(array_filter($checks, static fn (array $check): bool => ($check['status'] ?? null) === 'FAILURE'));
        $agreed = $failures > 0 ? 1 : 0;

        if ($code !== $agreed) {
            $problems[] = sprintf(
                'The report has %d failed checks, so the suite must exit with code %d. The exit code shows an error or an incomplete run.',
                $failures,
                $agreed,
            );
        }

        if ($failed !== []) {
            $problems[] = 'Failed checks: ' . implode(', ', $failed) . '.';
        }

        if ($stale !== []) {
            $problems[] = 'Ignored checks now pass. Remove them from the ignore list: ' . implode(', ', $stale) . '.';
        }

        if ($problems !== []) {
            return self::row($scenario, self::FAILED, false, $exit . ' ' . implode(' ', $problems));
        }

        $verdict = $count['SUCCESS'] > 0 ? self::PASSED : self::SKIPPED;
        $detail = sprintf('%s %d checks passed, %d warnings.', $exit, $count['SUCCESS'], $count['WARNING']);

        if ($verdict === self::SKIPPED && is_string($entry['reason'] ?? null)) {
            $detail .= ' ' . $entry['reason'];
        }

        if ($ignored !== []) {
            $detail .= ' Ignored: ' . implode('; ', $ignored) . '.';
        }

        if ($verdict !== $expected) {
            $detail .= sprintf(' Expected %s.', $expected);
        }

        return self::row($scenario, $verdict, $verdict === $expected, $detail);
    }

    /**
     * @param list<Check>|null $checks
     */
    private static function raw(?array $checks): string
    {
        if ($checks === null) {
            return '';
        }

        $statuses = array_count_values(array_map(
            static fn (array $check): string => is_string($check['status'] ?? null) ? $check['status'] : '?',
            $checks,
        ));

        return sprintf(' Suite result for information: %d passed, %d failed.', $statuses['SUCCESS'] ?? 0, $statuses['FAILURE'] ?? 0);
    }

    /**
     * @return Row
     */
    private static function row(string $scenario, string $verdict, bool $ok, string $detail): array
    {
        return ['scenario' => $scenario, 'verdict' => $verdict, 'ok' => $ok, 'detail' => $detail];
    }
}
