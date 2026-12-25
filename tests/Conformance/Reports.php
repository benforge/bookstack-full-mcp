<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Conformance;

/** @phpstan-type Check array{id: string, status: string} */
final class Reports
{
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
     * Gives the checks of a report, or the problem of an incomplete report.
     * The report must be a JSON list, and each check a JSON object.
     *
     * @return list<Check>|string
     */
    public static function checks(mixed $report): array|string
    {
        if (! is_array($report) || ! array_is_list($report)) {
            return 'The report is not a JSON list of checks.';
        }

        $checks = [];

        foreach ($report as $index => $check) {
            $number = $index + 1;

            if (! $check instanceof \stdClass) {
                return sprintf('Check %d of the report is not an object.', $number);
            }

            $fields = self::check($check, $number);
            if (is_string($fields)) {
                return $fields;
            }

            $checks[] = $fields;
        }

        return $checks;
    }

    /**
     * Gives the problem when the output of the suite does not show a normal end
     * of the run with this report, or null. The problem never quotes the output.
     *
     * @param list<Check> $checks
     */
    public static function end(?string $output, array $checks): ?string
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
    public static function isSkipSignal(string $scenario, array $check): bool
    {
        return $check['status'] === 'SKIPPED' || (self::SKIP_SIGNALS[$scenario] ?? null) === [$check['id'], $check['status']];
    }

    /**
     * @param list<Check>|string $checks
     */
    public static function raw(array|string $checks): string
    {
        if (is_string($checks)) {
            return '';
        }

        $statuses = array_count_values(array_column($checks, 'status'));

        return sprintf(' Suite result for information: %d passed, %d failed.', $statuses['SUCCESS'] ?? 0, $statuses['FAILURE'] ?? 0);
    }

    /** @return Check|string */
    private static function check(\stdClass $check, int $number): array|string
    {
        $fields = get_object_vars($check);
        $id = $fields['id'] ?? null;
        $status = $fields['status'] ?? null;
        if (! is_string($id) || $id === '') {
            return sprintf('Check %d of the report has no id.', $number);
        }

        if (! is_string($status) || ! in_array($status, self::STATUSES, true)) {
            return sprintf('Check %d of the report has no known status.', $number);
        }

        return ['id' => $id, 'status' => $status];
    }
}
