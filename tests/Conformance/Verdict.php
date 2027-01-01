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
 * @phpstan-import-type Check from Reports
 *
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

    /**
     * @param array<array-key, mixed> $leg The decisions for one leg of one profile.
     * @param list<string> $listed The scenarios that the suite lists for the profile.
     * @param array<string, mixed> $results The reports of the scenarios that ran, as results() gives them.
     * @param array<string, int> $codes The exit codes of the suite for each scenario that ran.
     * @param array<string, string> $outputs The output of the suite for each scenario that ran.
     *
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
                $rows[] = self::row($scenario, self::NOT_APPLICABLE, true, $notApplicable[$scenario] . Reports::raw(Reports::checks($report)));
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
     * @param array<array-key, mixed> $entry
     *
     * @return Row
     */
    private static function required(string $scenario, array $entry, bool $reported, mixed $report, ?int $code, ?string $output): array
    {
        $expected = self::expected($entry['expect'] ?? null);
        $ignore = is_array($entry['ignore'] ?? null) ? $entry['ignore'] : [];
        $exit = $code === null ? 'The runner recorded no exit code.' : sprintf('Suite exit code %d.', $code);

        if (! $reported || $report === []) {
            return self::row($scenario, self::MISSING, false, $exit . ' The suite gave no checks for this scenario.');
        }

        $checks = Reports::checks($report);

        if (is_string($checks)) {
            return self::row($scenario, self::INVALID, false, $exit . ' ' . $checks);
        }

        $summary = ScenarioChecks::summarize($scenario, $checks, $ignore);
        $problems = self::problems($code, $output, $checks, $summary);
        if ($problems !== []) {
            return self::row($scenario, self::FAILED, false, $exit . ' ' . implode(' ', $problems));
        }

        return self::expectedVerdict($scenario, $entry, $exit, $expected, $summary);
    }

    private static function expected(mixed $expect): string
    {
        return is_string($expect) ? (self::EXPECTED[$expect] ?? self::PASSED) : self::PASSED;
    }

    /**
     * @param list<Check> $checks
     *
     * @return list<string>
     */
    private static function problems(?int $code, ?string $output, array $checks, ScenarioChecks $summary): array
    {
        $problems = [];
        $exitMismatch = self::exitMismatch($code, $checks);
        if ($exitMismatch !== null) {
            $problems[] = $exitMismatch;
        }

        $end = Reports::end($output, $checks);

        if ($end !== null) {
            $problems[] = $end;
        }

        if ($summary->failed !== []) {
            $problems[] = 'Failed checks: ' . implode(', ', $summary->failed) . '.';
        }

        if ($summary->stale !== []) {
            $problems[] = 'Ignored checks now pass. Remove them from the ignore list: ' . implode(', ', $summary->stale) . '.';
        }

        return $problems;
    }

    /** @param list<Check> $checks */
    private static function exitMismatch(?int $code, array $checks): ?string
    {
        $failures = count(array_filter($checks, static fn (array $check): bool => $check['status'] === 'FAILURE'));
        $expected = $failures > 0 ? 1 : 0;
        if ($code === $expected) {
            return null;
        }

        return sprintf(
            'The report has %d failed checks, so the suite must exit with code %d. The exit code shows an error or an incomplete run.',
            $failures,
            $expected,
        );
    }

    /**
     * @param array<array-key, mixed> $entry
     *
     * @return Row
     */
    private static function expectedVerdict(string $scenario, array $entry, string $exit, string $expected, ScenarioChecks $summary): array
    {
        $verdict = match (true) {
            $summary->passed > 0 => self::PASSED,
            $summary->other === null => self::SKIPPED,
            default => self::INCONCLUSIVE,
        };
        $detail = sprintf('%s %d checks passed, %d warnings.', $exit, $summary->passed, $summary->warnings);

        if ($verdict === self::INCONCLUSIVE) {
            $detail .= sprintf(' No check passed, and the check %s is no skip signal of the suite.', $summary->other);
        }

        if ($verdict === self::SKIPPED && is_string($entry['reason'] ?? null)) {
            $detail .= ' ' . $entry['reason'];
        }

        if ($summary->ignored !== []) {
            $detail .= ' Ignored: ' . implode('; ', $summary->ignored) . '.';
        }

        if ($verdict !== $expected) {
            $detail .= sprintf(' Expected %s.', $expected);
        }

        return self::row($scenario, $verdict, $verdict === $expected, $detail);
    }

    /**
     * @return Row
     */
    private static function row(string $scenario, string $verdict, bool $ok, string $detail): array
    {
        return ['scenario' => $scenario, 'verdict' => $verdict, 'ok' => $ok, 'detail' => $detail];
    }
}
