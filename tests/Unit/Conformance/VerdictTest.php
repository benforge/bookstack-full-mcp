<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Conformance\Reports;
use BookStackFullMcp\Tests\Conformance\Verdict;
use BookStackFullMcp\Tests\Conformance\VerdictTable;
use BookStackFullMcp\Tests\Http\Support\Json;

/**
 * One check as json_decode() gives it without the associative flag: a JSON
 * object stays an object.
 */
function conformanceCheck(string $id, string $status): stdClass
{
    return (object) ['id' => $id, 'status' => $status];
}

/**
 * @return array<string, mixed>
 */
function conformanceLeg(): array
{
    return [
        'run' => [
            'tools-list' => ['expect' => 'pass'],
            'server-stateless' => ['expect' => 'pass', 'ignore' => ['sep-2575-diagnostic' => 'Needs the tool test_missing_capability of the reference server.']],
            'server-session-lifecycle' => ['expect' => 'skip', 'reason' => 'The module is stateless.'],
        ],
        'not_applicable' => ['prompts-get-simple' => 'The module does not declare the prompts capability.'],
    ];
}

/**
 * @return array<array-key, mixed>
 */
function conformanceJson(string $file): array
{
    $data = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/Conformance/' . $file), true, flags: JSON_THROW_ON_ERROR);

    return is_array($data) ? $data : [];
}

const CONFORMANCE_LISTED = ['tools-list', 'server-stateless', 'server-session-lifecycle', 'prompts-get-simple'];

/**
 * The exit codes of the suite that agree with conformanceResults(): 1 when a check fails.
 *
 * @return array<string, int>
 */
function conformanceCodes(): array
{
    return ['tools-list' => 0, 'server-stateless' => 1, 'server-session-lifecycle' => 0];
}

/**
 * The output of the suite 0.2.0 at the normal end of a run for one scenario:
 * the summary that it prints after it saves the report, just before it exits
 * (dist/index.js of the pinned release).
 */
function conformanceEnd(mixed $report): string
{
    $statuses = [];

    foreach (is_array($report) ? $report : [] as $check) {
        $statuses[] = $check instanceof stdClass && is_string($check->status ?? null) ? $check->status : '';
    }

    $counts = array_count_values($statuses);
    $passed = $counts['SUCCESS'] ?? 0;
    $failed = $counts['FAILURE'] ?? 0;

    return "Results saved to results/server-scenario\nChecks:\n  [check] STATUS description\n\nTest Results:\n"
        . sprintf("Passed: %d/%d, %d failed, %d warnings\n", $passed, $passed + $failed, $failed, $counts['WARNING'] ?? 0);
}

/**
 * @param array<string, mixed> $results
 * @param array<array-key, mixed> $leg
 * @param list<string> $listed
 * @param array<string, int>|null $codes
 * @param array<string, string>|null $outputs The output of the suite for each scenario. By default, the output of a normal end for each report.
 *
 * @return array<string, array{verdict: string, ok: bool, detail: string}>
 */
function conformanceRows(array $results, array $leg = [], array $listed = CONFORMANCE_LISTED, ?array $codes = null, ?array $outputs = null): array
{
    $rows = [];
    $outputs ??= array_map(conformanceEnd(...), $results);

    foreach (Verdict::judge($leg === [] ? conformanceLeg() : $leg, $listed, $results, $codes ?? conformanceCodes(), $outputs) as $row) {
        $rows[$row['scenario']] = ['verdict' => $row['verdict'], 'ok' => $row['ok'], 'detail' => $row['detail']];
    }

    return $rows;
}

/**
 * @return array<string, list<stdClass>>
 */
function conformanceResults(): array
{
    return [
        'tools-list' => [conformanceCheck('tools-list', 'SUCCESS'), conformanceCheck('wire-schema-valid', 'SUCCESS')],
        'server-stateless' => [conformanceCheck('sep-2575-discover', 'SUCCESS'), conformanceCheck('sep-2575-diagnostic', 'FAILURE')],
        'server-session-lifecycle' => [conformanceCheck('server-session-lifecycle-skipped', 'INFO')],
        'prompts-get-simple' => [conformanceCheck('prompts-get-simple', 'FAILURE')],
    ];
}

it('passes when each required scenario gives its expected verdict', function (): void {
    $rows = conformanceRows(conformanceResults());

    expect(array_map(static fn (array $row): array => [$row['verdict'], $row['ok']], $rows))->toBe([
        'tools-list' => ['passed', true],
        'server-stateless' => ['passed', true],
        'server-session-lifecycle' => ['skipped', true],
        'prompts-get-simple' => ['not applicable', true],
    ])
        ->and($rows['server-stateless']['detail'])->toContain('sep-2575-diagnostic')->toContain('test_missing_capability')
        ->and($rows['server-session-lifecycle']['detail'])->toContain('The module is stateless.')
        ->and($rows['prompts-get-simple']['detail'])->toContain('prompts capability');
});

it('fails when a check of a required scenario fails', function (): void {
    $results = conformanceResults();
    $results['tools-list'][] = conformanceCheck('tools-name-format', 'FAILURE');
    $rows = conformanceRows($results, codes: ['tools-list' => 1] + conformanceCodes());

    expect($rows['tools-list']['verdict'])->toBe('failed')
        ->and($rows['tools-list']['ok'])->toBeFalse()
        ->and($rows['tools-list']['detail'])->toContain('tools-name-format');
});

it('fails when the verdict of a required scenario is missing', function (array $checks): void {
    $results = conformanceResults();

    if ($checks === []) {
        unset($results['tools-list']);
    } else {
        $results['tools-list'] = [];
    }

    $rows = conformanceRows($results);

    expect($rows['tools-list']['verdict'])->toBe('missing')
        ->and($rows['tools-list']['ok'])->toBeFalse();
})->with([
    'no result folder' => [[]],
    'no checks' => [['empty']],
]);

it('fails a required scenario when the exit code of the suite does not agree with its report', function (string $scenario, int $code): void {
    $codes = conformanceCodes();
    $codes[$scenario] = $code;
    $rows = conformanceRows(conformanceResults(), codes: $codes);

    expect($rows[$scenario]['verdict'])->toBe('failed')
        ->and($rows[$scenario]['ok'])->toBeFalse()
        ->and($rows[$scenario]['detail'])->toContain(sprintf('exit code %d', $code));
})->with([
    'killed after a passed report' => ['tools-list', 137],
    'error after a passed report' => ['tools-list', 1],
    'usage error after a skipped report' => ['server-session-lifecycle', 2],
    'success with failed ignored checks' => ['server-stateless', 0],
]);

it('fails a required scenario without an exit code, also without a report', function (bool $report): void {
    $results = conformanceResults();
    $codes = conformanceCodes();
    unset($codes['tools-list']);

    if (! $report) {
        unset($results['tools-list']);
    }

    $rows = conformanceRows($results, codes: $codes);

    expect($rows['tools-list']['ok'])->toBeFalse()
        ->and($rows['tools-list']['detail'])->toContain('no exit code');
})->with(['with a report' => [true], 'without a report' => [false]]);

it('shows the exit code of each required scenario, also without a report', function (): void {
    $results = conformanceResults();
    unset($results['tools-list']);
    $rows = conformanceRows($results, codes: ['tools-list' => 137] + conformanceCodes());

    expect($rows['tools-list']['verdict'])->toBe('missing')
        ->and($rows['tools-list']['detail'])->toContain('exit code 137')
        ->and($rows['server-stateless']['detail'])->toContain('exit code 1')
        ->and($rows['server-session-lifecycle']['detail'])->toContain('exit code 0');
});

it('fails a required scenario without the proof of a normal end of the suite', function (string $output, string $problem): void {
    $rows = conformanceRows(conformanceResults(), outputs: ['server-stateless' => $output] + array_map(conformanceEnd(...), conformanceResults()));

    expect($rows['server-stateless']['verdict'])->toBe('failed')
        ->and($rows['server-stateless']['ok'])->toBeFalse()
        ->and($rows['server-stateless']['detail'])->toContain('Suite exit code 1.')->toContain($problem)
        ->and(str_contains($rows['server-stateless']['detail'], 'private diagnostic'))->toBeFalse();
})->with([
    'an error of the server leg after the report' => [
        "Results saved to results/server-stateless\nServer test error: Error: private diagnostic\n",
        'The suite reported an error of its command line.',
    ],
    'an error of the authorization leg after the report' => [
        "Results saved to results/server-stateless\nAuthorization server test error: Error: private diagnostic\n",
        'The suite reported an error of its command line.',
    ],
    'an error after the summary' => [
        "Test Results:\nPassed: 1/2, 1 failed, 0 warnings\nServer test error: Error: private diagnostic\n",
        'The suite reported an error of its command line.',
    ],
    'no summary' => [
        "Results saved to results/server-stateless\n",
        'The suite output has no proof of a normal end.',
    ],
    'a summary without its heading' => [
        "Passed: 1/2, 1 failed, 0 warnings\n",
        'The suite output has no proof of a normal end.',
    ],
    'two summaries' => [
        "Test Results:\nPassed: 1/2, 1 failed, 0 warnings\nTest Results:\nPassed: 1/2, 1 failed, 0 warnings\n",
        'The suite output has no proof of a normal end.',
    ],
    'a summary that does not agree with the report' => [
        "Test Results:\nPassed: 2/2, 0 failed, 0 warnings\n",
        'The summary of the suite does not agree with the report.',
    ],
]);

it('fails a required scenario when the runner recorded no output of the suite', function (): void {
    $outputs = array_map(conformanceEnd(...), conformanceResults());
    unset($outputs['tools-list']);
    $rows = conformanceRows(conformanceResults(), outputs: $outputs);

    expect([$rows['tools-list']['verdict'], $rows['tools-list']['ok']])->toBe(['failed', false])
        ->and($rows['tools-list']['detail'])->toContain('The runner recorded no output of the suite.');
});

it('accepts the same report and exit code 1 at the normal end of the suite', function (): void {
    $rows = conformanceRows(conformanceResults(), outputs: ['server-stateless' => conformanceEnd(conformanceResults()['server-stateless'])]);

    expect([$rows['server-stateless']['verdict'], $rows['server-stateless']['ok']])->toBe(['passed', true])
        ->and($rows['server-stateless']['detail'])->toContain('Suite exit code 1.')->toContain('sep-2575-diagnostic');
});

it('reads the output of the suite for each scenario of one leg', function (): void {
    expect(Reports::outputs(__DIR__ . '/outputs', 'server'))->toBe([
        'server-stateless' => "Test Results:\nPassed: 1/1, 0 failed, 0 warnings\n",
        'tools-list' => "Server test error: Error\n",
    ])
        ->and(Reports::outputs(__DIR__ . '/outputs', 'authorization'))->toBe([
            'authorization-server-metadata-endpoint' => "Test Results:\nPassed: 1/1, 0 failed, 0 warnings\n",
        ]);
});

it('reads the exit code of each scenario that the runner recorded', function (): void {
    $output = "tools-list 0\nserver-stateless 1\nping 137\nnot a line\ncaching x\n";

    expect(Reports::codes($output))->toBe(['tools-list' => 0, 'server-stateless' => 1, 'ping' => 137]);
});

it('fails a required scenario with an incomplete report', function (mixed $report, string $problem): void {
    $results = conformanceResults();
    $results['server-session-lifecycle'] = $report;
    $rows = conformanceRows($results);

    expect($rows['server-session-lifecycle']['verdict'])->toBe('invalid report')
        ->and($rows['server-session-lifecycle']['ok'])->toBeFalse()
        ->and($rows['server-session-lifecycle']['detail'])->toContain('exit code 0')->toContain($problem);
})->with([
    'an empty check' => [[new stdClass()], 'Check 1 of the report has no id.'],
    'a check without a status' => [[conformanceCheck('server-session-lifecycle-skipped', 'INFO'), (object) ['id' => 'next']], 'Check 2 of the report has no known status.'],
    'a check with an unknown status' => [[conformanceCheck('server-session-lifecycle-skipped', 'PENDING')], 'Check 1 of the report has no known status.'],
    'a check without an id' => [[(object) ['status' => 'INFO']], 'Check 1 of the report has no id.'],
    'a check with an empty id' => [[conformanceCheck('', 'INFO')], 'Check 1 of the report has no id.'],
    'a check that is not an object' => [['server-session-lifecycle-skipped'], 'Check 1 of the report is not an object.'],
    'a check that is a JSON list' => [[['id' => 'server-session-lifecycle-skipped', 'status' => 'INFO']], 'Check 1 of the report is not an object.'],
    'a check instead of a list' => [conformanceCheck('server-session-lifecycle-skipped', 'INFO'), 'The report is not a JSON list of checks.'],
    'an object with number keys instead of a list' => [(object) ['0' => conformanceCheck('server-session-lifecycle-skipped', 'INFO')], 'The report is not a JSON list of checks.'],
    'no JSON' => [null, 'The report is not a JSON list of checks.'],
]);

it('accepts a skipped scenario only with the skip signal of the suite', function (array $checks): void {
    $results = conformanceResults();
    $results['server-session-lifecycle'] = $checks;
    $rows = conformanceRows($results);

    expect($rows['server-session-lifecycle']['verdict'])->toBe('inconclusive')
        ->and($rows['server-session-lifecycle']['ok'])->toBeFalse()
        ->and($rows['server-session-lifecycle']['detail'])->toContain('no skip signal');
})->with([
    'another check' => [[conformanceCheck('server-session-lifecycle-note', 'INFO')]],
    'the signal with another status' => [[conformanceCheck('server-session-lifecycle-skipped', 'WARNING')]],
    'the signal of another scenario' => [[conformanceCheck('server-sse-multiple-streams-session', 'WARNING')]],
    'the signal and another check' => [[conformanceCheck('server-session-lifecycle-skipped', 'INFO'), conformanceCheck('hint', 'WARNING')]],
]);

it('accepts the skip signals of the pinned suite', function (string $scenario, array $checks): void {
    $leg = ['run' => [$scenario => ['expect' => 'skip', 'reason' => 'The module is stateless.']], 'not_applicable' => []];
    $rows = conformanceRows([$scenario => $checks], $leg, [$scenario], [$scenario => 0]);

    expect([$rows[$scenario]['verdict'], $rows[$scenario]['ok']])->toBe(['skipped', true]);
})->with([
    'session lifecycle on a stateless server' => ['server-session-lifecycle', [conformanceCheck('server-session-lifecycle-skipped', 'INFO')]],
    'multiple SSE streams without a session' => ['server-sse-multiple-streams', [conformanceCheck('server-sse-multiple-streams-session', 'WARNING')]],
    'checks that the suite skipped' => ['caching', [conformanceCheck('caching-a', 'SKIPPED'), conformanceCheck('caching-b', 'SKIPPED')]],
]);

it('does not count a skipped scenario as a success', function (): void {
    $results = conformanceResults();
    $results['tools-list'] = [conformanceCheck('tools-list', 'SKIPPED')];
    $results['server-session-lifecycle'] = [conformanceCheck('server-session-lifecycle', 'SUCCESS')];
    $rows = conformanceRows($results);

    expect([$rows['tools-list']['verdict'], $rows['tools-list']['ok']])->toBe(['skipped', false])
        ->and([$rows['server-session-lifecycle']['verdict'], $rows['server-session-lifecycle']['ok']])->toBe(['passed', false]);
});

it('fails when an ignored check passes, so that the ignore entry goes away', function (): void {
    $results = conformanceResults();
    $results['server-stateless'][1] = conformanceCheck('sep-2575-diagnostic', 'SUCCESS');
    $rows = conformanceRows($results, codes: ['server-stateless' => 0] + conformanceCodes());

    expect($rows['server-stateless']['verdict'])->toBe('failed')
        ->and($rows['server-stateless']['ok'])->toBeFalse()
        ->and($rows['server-stateless']['detail'])->toContain('sep-2575-diagnostic');
});

it('fails for a scenario of the suite without a decision and for a decision without a scenario', function (): void {
    $listed = [...array_diff(CONFORMANCE_LISTED, ['prompts-get-simple']), 'caching'];
    $rows = conformanceRows(conformanceResults(), [], $listed);

    expect([$rows['caching']['verdict'], $rows['caching']['ok']])->toBe(['unclassified', false])
        ->and([$rows['prompts-get-simple']['verdict'], $rows['prompts-get-simple']['ok']])->toBe(['unknown', false]);
});

it('reads the scenario names of the suite listing', function (): void {
    $output = "Server scenarios (test against a server):\n"
        . "  - server-initialize [2025-06-18,2025-11-25]\n"
        . "  - tools-list [2025-06-18,2025-11-25,2026-07-28,draft]\n";

    expect(Reports::listed($output))->toBe(['server-initialize', 'tools-list']);
});

it('reads one checks file for each scenario folder of the suite', function (): void {
    $results = Reports::results(__DIR__ . '/results', 'server-');

    expect(array_keys($results))->toBe(['server-stateless', 'tools-list'])
        ->and($results['tools-list'])->toEqual([
            conformanceCheck('tools-list', 'SUCCESS'),
            conformanceCheck('wire-schema-valid', 'SUCCESS'),
        ]);
});

it('keeps the JSON type of an incomplete checks file', function (): void {
    $results = Reports::results(__DIR__ . '/results-invalid', 'server-');

    expect($results)->toEqual([
        'caching' => conformanceCheck('caching', 'SUCCESS'),
        'ping' => null,
        'tools-call' => (object) ['0' => conformanceCheck('tools-call', 'SUCCESS')],
        'tools-list' => [new stdClass()],
    ]);

    $scenarios = ['caching', 'ping', 'tools-call', 'tools-list'];
    $leg = ['run' => array_fill_keys($scenarios, ['expect' => 'pass']), 'not_applicable' => []];
    $rows = conformanceRows($results, $leg, $scenarios, array_fill_keys($scenarios, 0));

    expect(array_map(static fn (array $row): array => [$row['verdict'], $row['ok']], $rows))->toBe(array_fill_keys($scenarios, ['invalid report', false]))
        ->and($rows['tools-call']['detail'])->toContain('The report is not a JSON list of checks.');
});

it('writes one table row for each scenario of the profile', function (): void {
    $outputs = array_map(conformanceEnd(...), conformanceResults());
    $markdown = VerdictTable::markdown('2026-07-28', ['server' => Verdict::judge(conformanceLeg(), CONFORMANCE_LISTED, conformanceResults(), conformanceCodes(), $outputs)]);

    expect($markdown)->toStartWith('### MCP conformance 2026-07-28')
        ->toContain('| server | tools-list | passed |')
        ->toContain('| server | server-session-lifecycle | skipped |')
        ->toContain('| server | prompts-get-simple | not applicable |');
});

it('decides each scenario of the three profiles with a reason', function (): void {
    $profiles = conformanceJson('profiles.json');

    expect(array_keys($profiles))->toBe(['2026-07-28', '2025-11-25', '2025-06-18']);

    foreach (array_keys($profiles) as $profile) {
        $legs = Json::array($profiles, (string) $profile);
        expect(array_keys($legs))->toBe(['server', 'authorization']);

        expectConformanceLegDecisions($legs);
    }
});

it('pins the reviewed release of the official suite', function (): void {
    $package = Json::array(conformanceJson('package-lock.json'), 'packages');
    $suite = Json::array($package, 'node_modules/@modelcontextprotocol/conformance');

    expect(Json::get(conformanceJson('package.json'), 'dependencies'))->toBe(['@modelcontextprotocol/conformance' => '0.2.0'])
        ->and(Json::string($suite, 'version'))->toBe('0.2.0')
        ->and(Json::string($suite, 'integrity'))
        ->toBe('sha512-Z9uY8+/QmyzxQ48gC5dof0gsg3GVwbyOVF2AHe2GmHFzFLaRpz926sPqRkhjAJ9V6rMkqn76U/cnhgHSFKeXGg==');
});

/** @param array<array-key, mixed> $legs */
function expectConformanceLegDecisions(array $legs): void
{
    foreach (array_keys($legs) as $name) {
        $leg = Json::array($legs, (string) $name);
        $run = Json::array($leg, 'run');
        $notApplicable = Json::array($leg, 'not_applicable');
        expect(array_keys($leg))->toBe(['run', 'not_applicable'])
            ->and(array_intersect_key($run, $notApplicable))->toBe([]);

        expectConformanceScenarioReasons($run);

        foreach ($notApplicable as $reason) {
            expect(is_string($reason) && trim($reason) !== '')->toBeTrue();
        }
    }
}

/** @param array<array-key, mixed> $run */
function expectConformanceScenarioReasons(array $run): void
{
    foreach (array_keys($run) as $scenario) {
        $entry = Json::array($run, (string) $scenario);
        $expect = Json::string($entry, 'expect');
        expect($expect)->toBeIn(['pass', 'skip']);

        $reasons = Json::get($entry, 'ignore') ?? [];
        expect($reasons)->toBeArray();
        $reasons = is_array($reasons) ? $reasons : [];

        if ($expect === 'skip') {
            $reasons[] = Json::string($entry, 'reason');
        }

        foreach ($reasons as $reason) {
            expect(is_string($reason) && trim($reason) !== '')->toBeTrue();
        }
    }
}
