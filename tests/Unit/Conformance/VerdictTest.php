<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Conformance\Verdict;
use BookStackFullMcp\Tests\Http\Support\Json;

/**
 * @return array{status: string, id: string}
 */
function conformanceCheck(string $id, string $status): array
{
    return ['id' => $id, 'status' => $status];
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
 * @param array<string, list<array<array-key, mixed>>> $results
 * @param array<array-key, mixed> $leg
 * @param list<string> $listed
 * @return array<string, array{verdict: string, ok: bool, detail: string}>
 */
function conformanceRows(array $results, array $leg = [], array $listed = CONFORMANCE_LISTED): array
{
    $rows = [];

    foreach (Verdict::judge($leg === [] ? conformanceLeg() : $leg, $listed, $results) as $row) {
        $rows[$row['scenario']] = ['verdict' => $row['verdict'], 'ok' => $row['ok'], 'detail' => $row['detail']];
    }

    return $rows;
}

/**
 * @return array<string, list<array<array-key, mixed>>>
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
    $rows = conformanceRows($results);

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

it('does not count a skipped scenario as a success', function (): void {
    $results = conformanceResults();
    $results['tools-list'] = [conformanceCheck('tools-list', 'SKIPPED'), conformanceCheck('note', 'INFO'), conformanceCheck('hint', 'WARNING')];
    $results['server-session-lifecycle'] = [conformanceCheck('server-session-lifecycle', 'SUCCESS')];
    $rows = conformanceRows($results);

    expect([$rows['tools-list']['verdict'], $rows['tools-list']['ok']])->toBe(['skipped', false])
        ->and([$rows['server-session-lifecycle']['verdict'], $rows['server-session-lifecycle']['ok']])->toBe(['passed', false]);
});

it('fails when an ignored check passes, so that the ignore entry goes away', function (): void {
    $results = conformanceResults();
    $results['server-stateless'][1] = conformanceCheck('sep-2575-diagnostic', 'SUCCESS');
    $rows = conformanceRows($results);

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

    expect(Verdict::listed($output))->toBe(['server-initialize', 'tools-list']);
});

it('reads one checks file for each scenario folder of the suite', function (): void {
    $results = Verdict::results(__DIR__ . '/results', 'server-');

    expect(array_keys($results))->toBe(['server-stateless', 'tools-list'])
        ->and($results['tools-list'])->toBe([
            ['id' => 'tools-list', 'status' => 'SUCCESS'],
            ['id' => 'wire-schema-valid', 'status' => 'SUCCESS'],
        ]);
});

it('writes one table row for each scenario of the profile', function (): void {
    $markdown = Verdict::markdown('2026-07-28', ['server' => Verdict::judge(conformanceLeg(), CONFORMANCE_LISTED, conformanceResults())]);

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

        foreach (array_keys($legs) as $name) {
            $leg = Json::array($legs, (string) $name);
            $run = Json::array($leg, 'run');
            $notApplicable = Json::array($leg, 'not_applicable');
            expect(array_keys($leg))->toBe(['run', 'not_applicable'])
                ->and(array_intersect_key($run, $notApplicable))->toBe([]);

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

            foreach ($notApplicable as $reason) {
                expect(is_string($reason) && trim($reason) !== '')->toBeTrue();
            }
        }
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
