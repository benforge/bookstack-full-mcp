<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Conformance;

/**
 * Gives one verdict for each scenario of the official MCP conformance suite in
 * one profile, from the decisions of tests/Conformance/profiles.json.
 *
 * A required scenario must give its expected verdict: "passed" when at least
 * one check passes and no check fails, "skipped" when each check is a skip
 * signal of the suite. A missing or incomplete report, a failed check that is
 * not ignored, an ignored check that passes, a report without a passed check
 * or a skip signal, and a scenario without a decision make the control fail.
 *
 * The suite 0.2.0 exits with code 1 when a check of the scenario fails, and
 * with code 0 when no check fails. Another exit code, or an exit code that
 * does not agree with the report, means that the run did not complete. Then
 * the control fails, also when the report seems valid.
 *
 * The suite also exits with code 1 when its command line reports an error,
 * also after it saved the report. Only its summary shows a normal end: after
 * it saves the report, it prints "Test Results:" and one line
 * "Passed: <passed>/<passed + failed>, <failed> failed, <warnings> warnings",
 * then it exits. The control fails without this summary, when the summary does
 * not agree with the report, and when the output has the error line of the
 * command line. The table never shows the output of the suite.
 *
 * @phpstan-type Check array{id: string, status: string}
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

    public const string INVALID = 'invalid report';

    public const string INCONCLUSIVE = 'inconclusive';

    private const array EXPECTED = ['pass' => self::PASSED, 'skip' => self::SKIPPED];

    /** The statuses of a check in the suite 0.2.0. */
    private const array STATUSES = ['SUCCESS', 'FAILURE', 'WARNING', 'INFO', 'SKIPPED'];

    /**
     * The check that the suite 0.2.0 writes, alone, when the scenario cannot
     * run on a server without sessions: [id, status]. A check with the status
     * SKIPPED is also a skip signal.
     */
    private const array SKIP_SIGNALS = [
        'server-session-lifecycle' => ['server-session-lifecycle-skipped', 'INFO'],
        'server-sse-multiple-streams' => ['server-sse-multiple-streams-session', 'WARNING'],
    ];

    /** The summary that the suite 0.2.0 prints at the normal end of a run for one scenario. */
    private const string SUMMARY = '/^Test Results:\nPassed: (\d+)\/(\d+), (\d+) failed, (\d+) warnings$/m';

    /** The line that the suite 0.2.0 prints when its command line for the server or the authorization server leg fails. */
    private const string ERROR = '/^(?:Server|Authorization server) test error:/m';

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
     * Reads the report of each scenario from the output folder of the suite.
     * Each scenario has the folder <prefix><scenario>-<timestamp> with checks.json.
     * The report stays as it is: a JSON object stays an object, so that the
     * verdict can tell a JSON list from an object with number keys. A file
     * that is not JSON gives null.
     *
     * @return array<string, mixed>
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

            $results[$match[1]] = json_decode((string) file_get_contents($file));
        }

        ksort($results);

        return $results;
    }

    /**
     * Reads the output of the suite for each scenario of one leg. The runner
     * writes it to <folder>/<leg>-<scenario>.log.
     *
     * @return array<string, string>
     */
    public static function outputs(string $folder, string $leg): array
    {
        $outputs = [];
        $files = glob($folder . '/' . $leg . '-*.log');

        foreach ($files === false ? [] : $files as $file) {
            $outputs[substr(basename($file, '.log'), strlen($leg) + 1)] = (string) file_get_contents($file);
        }

        ksort($outputs);

        return $outputs;
    }

    /**
     * @param array<array-key, mixed> $leg The decisions for one leg of one profile.
     * @param list<string> $listed The scenarios that the suite lists for the profile.
     * @param array<string, mixed> $results The reports of the scenarios that ran, as results() gives them.
     * @param array<string, int> $codes The exit codes of the suite for each scenario that ran.
     * @param array<string, string> $outputs The output of the suite for each scenario that ran.
     * @return list<Row>
     */
    public static function judge(array $leg, array $listed, array $results, array $codes, array $outputs): array
    {
        $run = is_array($leg['run'] ?? null) ? $leg['run'] : [];
        $notApplicable = is_array($leg['not_applicable'] ?? null) ? $leg['not_applicable'] : [];
        $rows = [];

        foreach ($listed as $scenario) {
            $reported = array_key_exists($scenario, $results);
            $report = $results[$scenario] ?? null;

            if (is_array($run[$scenario] ?? null)) {
                $rows[] = self::required($scenario, $run[$scenario], $reported, $report, $codes[$scenario] ?? null, $outputs[$scenario] ?? null);
            } elseif (is_string($notApplicable[$scenario] ?? null)) {
                $rows[] = self::row($scenario, self::NOT_APPLICABLE, true, $notApplicable[$scenario] . self::raw(self::checks($report)));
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
    public static function markdown(string $profile, array $legs, bool $public = false): string
    {
        $lines = [
            '### MCP conformance ' . $profile,
            '',
            '| Leg | Scenario | Verdict | Control |' . ($public ? '' : ' Detail |'),
            '| --- | --- | --- | --- |' . ($public ? '' : ' --- |'),
        ];

        foreach ($legs as $leg => $rows) {
            foreach ($rows as $row) {
                $scenario = $row['scenario'];
                if ($public && preg_match('/^[a-z0-9][a-z0-9-]*$/D', $scenario) !== 1) {
                    $scenario = '(name omitted)';
                }

                $line = sprintf('| %s | %s | %s | %s |', $leg, $scenario, $row['verdict'], $row['ok'] ? 'ok' : 'FAIL');
                $lines[] = $public ? $line : $line . ' ' . str_replace(['|', "\n"], ['\|', ' '], $row['detail']) . ' |';
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<array-key, mixed> $entry
     * @return Row
     */
    private static function required(string $scenario, array $entry, bool $reported, mixed $report, ?int $code, ?string $output): array
    {
        $expected = self::EXPECTED[is_string($entry['expect'] ?? null) ? $entry['expect'] : ''] ?? self::PASSED;
        $ignore = is_array($entry['ignore'] ?? null) ? $entry['ignore'] : [];
        $exit = $code === null ? 'The runner recorded no exit code.' : sprintf('Suite exit code %d.', $code);

        if (!$reported || $report === []) {
            return self::row($scenario, self::MISSING, false, $exit . ' The suite gave no checks for this scenario.');
        }

        $checks = self::checks($report);

        if (is_string($checks)) {
            return self::row($scenario, self::INVALID, false, $exit . ' ' . $checks);
        }

        $failed = [];
        $stale = [];
        $ignored = [];
        $other = null;
        $count = ['SUCCESS' => 0, 'WARNING' => 0];

        foreach ($checks as $check) {
            ['id' => $id, 'status' => $status] = $check;
            $reason = $ignore[$id] ?? null;
            $other ??= self::isSkipSignal($scenario, $check) ? null : $id;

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
        $failures = count(array_filter($checks, static fn (array $check): bool => $check['status'] === 'FAILURE'));
        $agreed = $failures > 0 ? 1 : 0;

        if ($code !== $agreed) {
            $problems[] = sprintf(
                'The report has %d failed checks, so the suite must exit with code %d. The exit code shows an error or an incomplete run.',
                $failures,
                $agreed,
            );
        }

        $end = self::end($output, $checks);

        if ($end !== null) {
            $problems[] = $end;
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

        $verdict = match (true) {
            $count['SUCCESS'] > 0 => self::PASSED,
            $other === null => self::SKIPPED,
            default => self::INCONCLUSIVE,
        };
        $detail = sprintf('%s %d checks passed, %d warnings.', $exit, $count['SUCCESS'], $count['WARNING']);

        if ($verdict === self::INCONCLUSIVE) {
            $detail .= sprintf(' No check passed, and the check %s is no skip signal of the suite.', $other);
        }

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
     * Gives the checks of a report, or the problem of an incomplete report.
     * The report must be a JSON list, and each check a JSON object.
     *
     * @return list<Check>|string
     */
    private static function checks(mixed $report): array|string
    {
        if (!is_array($report) || !array_is_list($report)) {
            return 'The report is not a JSON list of checks.';
        }

        $checks = [];

        foreach ($report as $index => $check) {
            $number = $index + 1;

            if (!$check instanceof \stdClass) {
                return sprintf('Check %d of the report is not an object.', $number);
            }

            $fields = get_object_vars($check);
            $id = $fields['id'] ?? null;
            $status = $fields['status'] ?? null;

            if (!is_string($id) || $id === '') {
                return sprintf('Check %d of the report has no id.', $number);
            }

            if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
                return sprintf('Check %d of the report has no known status.', $number);
            }

            $checks[] = ['id' => $id, 'status' => $status];
        }

        return $checks;
    }

    /**
     * Gives the problem when the output of the suite does not show a normal end
     * of the run with this report, or null. The problem never quotes the output.
     *
     * @param list<Check> $checks
     */
    private static function end(?string $output, array $checks): ?string
    {
        if ($output === null) {
            return 'The runner recorded no output of the suite.';
        }

        if (preg_match(self::ERROR, $output) === 1) {
            return 'The suite reported an error of its command line.';
        }

        if (preg_match_all(self::SUMMARY, $output, $matches, PREG_SET_ORDER) !== 1) {
            return 'The suite output has no proof of a normal end.';
        }

        $statuses = array_count_values(array_column($checks, 'status'));
        $passed = $statuses['SUCCESS'] ?? 0;
        $failed = $statuses['FAILURE'] ?? 0;
        $summary = array_map(intval(...), array_slice($matches[0], 1));

        if ($summary !== [$passed, $passed + $failed, $failed, $statuses['WARNING'] ?? 0]) {
            return 'The summary of the suite does not agree with the report.';
        }

        return null;
    }

    /**
     * @param Check $check
     */
    private static function isSkipSignal(string $scenario, array $check): bool
    {
        return $check['status'] === 'SKIPPED' || (self::SKIP_SIGNALS[$scenario] ?? null) === [$check['id'], $check['status']];
    }

    /**
     * @param list<Check>|string $checks
     */
    private static function raw(array|string $checks): string
    {
        if (is_string($checks)) {
            return '';
        }

        $statuses = array_count_values(array_column($checks, 'status'));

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
