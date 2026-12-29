<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Mutation\Control;
use BookStackFullMcp\Tests\Mutation\Plan;

/*
 * After a mutation batch, scripts/check-mutation.sh runs again, on the original
 * code and in the slot of the mutant, each test that killed a mutant. These
 * tests use the records that scripts/coverage-php.sh writes for the mutant
 * processes and the JUnit logs of the control runs: "control-<slot>.xml" and
 * the exit code in "control-<slot>.status".
 */

const CONTROL_ROOT = '/repository';

/**
 * The JUnit log of a mutant process that a test killed.
 */
function controlKill(string $class, string $name): string
{
    return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <testsuites>
          <testsuite name="{$class}">
            <testcase name="it passes first" class="{$class}"/>
            <testcase name="{$name}" file="tests/Http/X.php::{$name}" class="{$class}">
              <failure type="PHPUnit\Framework\ExpectationFailedException">{$name}Failed asserting that false is true.
        at tests/Http/X.php:12</failure>
            </testcase>
          </testsuite>
        </testsuites>
        XML;
}

/**
 * The JUnit log of a control run.
 *
 * @param array<string, string> $outcomes Outcome of each test, "Class::name" first: passed, failed, error or skipped.
 */
function controlJournal(array $outcomes): string
{
    $cases = '';
    foreach ($outcomes as $test => $outcome) {
        [$class, $name] = explode('::', $test, 2);
        $inside = match ($outcome) {
            'failed' => '<failure type="' . \PHPUnit\Framework\ExpectationFailedException::class . '">Failed asserting that false is true.</failure>',
            'error' => '<error type="RuntimeException">Boom</error>',
            'skipped' => '<skipped/>',
            default => '',
        };
        $cases .= "<testcase name=\"{$name}\" class=\"{$class}\">{$inside}</testcase>";
    }

    return "<?xml version=\"1.0\"?><testsuites><testsuite name=\"x\">{$cases}</testsuite></testsuites>";
}

function controlRemove(string $directory): void
{
    $files = glob("{$directory}/*");
    array_map(unlink(...), $files === false ? [] : $files);
    rmdir($directory);
}

/**
 * A folder with the records of mutant processes and the files of the control runs.
 *
 * @param list<array{status: int, file: string, slot: int, journal: ?string}> $mutants
 * @param array<int, array<string, ?string>> $controls Files of each slot: an absent or null entry writes no file.
 */
function controlFolder(array $mutants, array $controls = []): string
{
    $directory = sys_get_temp_dir() . '/bsfm-control-' . bin2hex(random_bytes(6));
    mkdir($directory);
    register_shutdown_function(controlRemove(...), $directory);
    foreach ($mutants as $index => $mutant) {
        file_put_contents("{$directory}/{$index}.record", sprintf("%d\t%s\t%d\n", $mutant['status'], CONTROL_ROOT . '/' . $mutant['file'], $mutant['slot']));
        if ($mutant['journal'] !== null) {
            file_put_contents("{$directory}/{$index}.xml", $mutant['journal']);
        }
    }

    foreach ($controls as $slot => $files) {
        foreach (['journal' => 'xml', 'status' => 'status'] as $key => $extension) {
            if (($files[$key] ?? null) !== null) {
                file_put_contents("{$directory}/control-{$slot}.{$extension}", $files[$key]);
            }
        }
    }

    return $directory;
}

/**
 * What the check of the report does when it accepts the report: save the plan from the records.
 *
 * @return list<string> The problems that the save gives.
 */
function controlSave(string $folder): array
{
    $files = glob("{$folder}/*.record");
    $tested = count(array_filter($files === false ? [] : $files, static fn (string $file): bool => ! str_starts_with((string) file_get_contents($file), "0\t")));

    return (new Control($folder, CONTROL_ROOT))->save('oauth-token', $tested);
}

/**
 * What "plan" and then "verify" give: the plan is saved from the records, as the plan command does,
 * and verify reads it.
 *
 * @return list<string>
 */
function controlProblems(string $folder): array
{
    controlSave($folder);

    return (new Control($folder, CONTROL_ROOT))->problems('oauth-token', controlDigest($folder));
}

/**
 * @return array{status: int, file: string, slot: int, journal: ?string}
 */
function controlMutant(int $slot, string $file = 'src/OAuth/Token.php', string $name = 'it checks the token', ?int $status = 1): array
{
    $killed = $status !== 0;

    return [
        'status' => $status ?? 1,
        'file' => $file,
        'slot' => $slot,
        'journal' => $killed ? controlKill('Tests\Http\TokenTest', $name) : null,
    ];
}

it('plans one filter for each slot with the tests that killed a mutant there', function (): void {
    $folder = controlFolder([
        controlMutant(1, 'src/OAuth/Token.php', 'it checks the token'),
        controlMutant(2, 'src/OAuth/Token.php', 'it checks the token'),
        controlMutant(1, 'src/OAuth/Scopes.php', 'it checks the token'),
        controlMutant(1, 'src/OAuth/Scopes.php', 'it reads (the) scopes'),
        controlMutant(2, 'src/OAuth/Scopes.php', 'it escaped', 0),
    ]);

    expect(controlSave($folder))->toBe([])
        ->and(Plan::load($folder)?->filters())->toBe([
        1 => '^Tests\\\\Http\\\\TokenTest\\:\\:it checks the token$|^Tests\\\\Http\\\\TokenTest\\:\\:it reads \\(the\\) scopes$',
        2 => '^Tests\\\\Http\\\\TokenTest\\:\\:it checks the token$',
    ]);
});

it('plans nothing when no test killed a mutant', function (): void {
    $folder = controlFolder([controlMutant(1, 'src/OAuth/Token.php', 'it escaped', 0)]);

    expect(controlProblems($folder))->toBe([])
        ->and(Plan::load($folder)?->filters())->toBe([]);
});

it('accepts a batch when each test that killed a mutant passes on the original code in its slot', function (): void {
    $passed = ['status' => '0', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => 'passed'])];
    $folder = controlFolder([controlMutant(1), controlMutant(2)], [1 => $passed, 2 => $passed]);

    expect(controlProblems($folder))->toBe([]);
});

it('refuses a test that fails on the original code in one slot only, and names the test, the slot and the mutant', function (string $outcome): void {
    $passed = ['status' => '0', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => 'passed'])];
    $failed = ['status' => '1', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => $outcome])];
    $folder = controlFolder([controlMutant(1), controlMutant(2), controlMutant(2, 'src/OAuth/Scopes.php')], [1 => $passed, 2 => $failed]);

    expect(controlProblems($folder))->toBe([
        'Batch oauth-token: test Tests\Http\TokenTest::it checks the token killed 2 mutants in slot 2: src/OAuth/Scopes.php (record 2), src/OAuth/Token.php (record 1), but it fails on the original code in slot 2.',
    ]);
})->with(['a failed expectation' => 'failed', 'an error' => 'error']);

it('gives one reference for each mutant, also when the same test killed several mutants of one file in one slot', function (): void {
    $failed = ['status' => '1', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => 'failed'])];
    $folder = controlFolder([controlMutant(2), controlMutant(2), controlMutant(2)], [2 => $failed]);

    expect(controlProblems($folder))->toBe([
        'Batch oauth-token: test Tests\Http\TokenTest::it checks the token killed 3 mutants in slot 2: src/OAuth/Token.php (record 0), src/OAuth/Token.php (record 1), src/OAuth/Token.php (record 2), but it fails on the original code in slot 2.',
    ])
        ->and(Plan::load($folder)?->filters())->toBe([2 => '^Tests\\\\Http\\\\TokenTest\\:\\:it checks the token$']);
});

it('refuses a test that does not run in the control run', function (string $outcome): void {
    $journal = $outcome === 'absent' ? ['Tests\Http\TokenTest::it is another test' => 'passed'] : ['Tests\Http\TokenTest::it checks the token' => $outcome];
    $folder = controlFolder([controlMutant(1)], [1 => ['status' => '0', 'journal' => controlJournal($journal)]]);

    expect(controlProblems($folder))->toBe([
        'Batch oauth-token: the control run of slot 1 did not run test Tests\Http\TokenTest::it checks the token, which killed 1 mutant: src/OAuth/Token.php (record 0).',
    ]);
})->with(['a skipped test' => 'skipped', 'a test that the filter did not select' => 'absent']);

it('refuses a control run that fails closed: no log, an unreadable log, no exit code', function (?string $status, ?string $journal, string $problem): void {
    $folder = controlFolder([controlMutant(1), controlMutant(1, 'src/OAuth/Scopes.php', 'it reads the scopes')], [1 => ['status' => $status, 'journal' => $journal]]);

    expect(controlProblems($folder))->toBe(['Batch oauth-token: ' . $problem]);
})->with([
    'no log' => ['0', null, 'the control run of slot 1 has no readable JUnit log, so it does not check the tests that killed 2 mutants: src/OAuth/Scopes.php (record 1), src/OAuth/Token.php (record 0).'],
    'empty log' => ['0', '', 'the control run of slot 1 has no readable JUnit log, so it does not check the tests that killed 2 mutants: src/OAuth/Scopes.php (record 1), src/OAuth/Token.php (record 0).'],
    'log that is not XML' => ['0', 'PHP Fatal error: out of memory', 'the control run of slot 1 has no readable JUnit log, so it does not check the tests that killed 2 mutants: src/OAuth/Scopes.php (record 1), src/OAuth/Token.php (record 0).'],
    'no exit code' => [null, '<testsuites/>', 'the control run of slot 1 has no exit code, so it does not check the tests that killed 2 mutants: src/OAuth/Scopes.php (record 1), src/OAuth/Token.php (record 0).'],
    'invalid exit code' => ['x', '<testsuites/>', 'the control run of slot 1 has no exit code, so it does not check the tests that killed 2 mutants: src/OAuth/Scopes.php (record 1), src/OAuth/Token.php (record 0).'],
]);

it('refuses a control run that exits with a code but has no failed test', function (): void {
    $journal = controlJournal(['Tests\Http\TokenTest::it checks the token' => 'passed']);
    $folder = controlFolder([controlMutant(1), controlMutant(1)], [1 => ['status' => '124', 'journal' => $journal]]);

    expect(controlProblems($folder))->toBe([
        'Batch oauth-token: the control run of slot 1 exited with code 124 and has no failed test among the tests that killed 2 mutants: src/OAuth/Token.php (record 0), src/OAuth/Token.php (record 1).',
    ]);
});

it('refuses a mutant whose failed test has no class or no name', function (): void {
    $journal = '<testsuites><testcase name="it fails"><failure type="X">it fails' . "\n" . 'at tests/Http/X.php:1</failure></testcase></testsuites>';
    $folder = controlFolder([['status' => 1, 'file' => 'src/OAuth/Token.php', 'slot' => 1, 'journal' => $journal]]);

    expect(controlProblems($folder))->toBe([
        'Batch oauth-token: the failed test of the mutant src/OAuth/Token.php (record 0) in slot 1 has no class or name, so the control run cannot select it.',
    ]);
});

it('plans and checks from the command line', function (): void {
    $passed = ['status' => '0', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => 'failed'])];
    $folder = controlFolder([controlMutant(3)], [3 => $passed]);
    $run = static function (string ...$arguments): array {
        exec(PHP_BINARY . ' scripts/check-mutation-control.php ' . implode(' ', array_map(escapeshellarg(...), $arguments)) . ' 2>&1', $lines, $code);

        return [$code, implode(PHP_EOL, $lines)];
    };

    expect($run('plan', $folder)[0])->toBe(1)
        ->and(controlSave($folder))->toBe([])
        ->and($run('plan', $folder))->toBe([0, "3\t^Tests\\\\Http\\\\TokenTest\\:\\:it checks the token$"])
        ->and($run('verify', 'oauth-token', $folder, controlDigest($folder))[0])->toBe(1)
        ->and($run('verify', 'oauth-token', $folder, controlDigest($folder))[1])->toContain('Batch oauth-token: test Tests\Http\TokenTest::it checks the token killed 1 mutant in slot 3: ')
        ->and($run('plan', $folder . '-missing')[0])->toBe(1)
        ->and($run('unknown', $folder)[0])->toBe(2);
});

it('refuses a batch whose evidence of a kill is gone after the plan, though the control run passes', function (Closure $lose): void {
    $passed = ['status' => '0', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => 'passed'])];
    $folder = controlFolder([controlMutant(1)], [1 => $passed]);
    controlSave($folder);
    $lose($folder);

    expect((new Control($folder, CONTROL_ROOT))->problems('oauth-token', controlDigest($folder)))->toBe([
        'Batch oauth-token: the record or the JUnit log of the mutant src/OAuth/Token.php (record 0) in slot 1 is missing or unreadable since the plan of the control run, so its killing test cannot be checked.',
    ]);
})->with([
    'no journal' => [fn (string $folder): bool => unlink("{$folder}/0.xml")],
    'empty journal' => [fn (string $folder): int|false => file_put_contents("{$folder}/0.xml", '')],
    'truncated journal' => [fn (string $folder): int|false => file_put_contents("{$folder}/0.xml", '<testsuites><testcase name="it checks')],
    'no record' => [fn (string $folder): bool => unlink("{$folder}/0.record")],
]);

it('refuses a batch whose control run failed a test, though the evidence of the kills is gone', function (): void {
    $failed = ['status' => '1', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => 'failed'])];
    $folder = controlFolder([controlMutant(1)], [1 => $failed]);
    controlSave($folder);
    unlink("{$folder}/0.xml");

    expect((new Control($folder, CONTROL_ROOT))->problems('oauth-token', controlDigest($folder)))->toContain(
        'Batch oauth-token: test Tests\Http\TokenTest::it checks the token killed 1 mutant in slot 1: src/OAuth/Token.php (record 0), but it fails on the original code in slot 1.',
    );
});

it('refuses a batch that has no readable plan', function (?string $plan): void {
    $passed = ['status' => '0', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => 'passed'])];
    $folder = controlFolder([controlMutant(1)], [1 => $passed]);
    if ($plan !== null) {
        file_put_contents("{$folder}/control-plan.json", $plan);
    }

    expect((new Control($folder, CONTROL_ROOT))->problems('oauth-token', controlDigest($folder)))->toBe([
        'Batch oauth-token: the plan of the control run is missing or unreadable (control-plan.json).',
    ]);
})->with(['no plan' => null, 'empty plan file' => '', 'plan that is not JSON' => 'PHP Fatal error', 'plan with a wrong shape' => '[{"slot":"x"}]']);

it('refuses from the command line a batch whose journal of a killed mutant is gone after the plan', function (): void {
    $passed = ['status' => '0', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => 'passed'])];
    $folder = controlFolder([controlMutant(1)], [1 => $passed]);
    $run = static function (string ...$arguments): array {
        exec(PHP_BINARY . ' scripts/check-mutation-control.php ' . implode(' ', array_map(escapeshellarg(...), $arguments)) . ' 2>&1', $lines, $code);

        return [$code, implode(PHP_EOL, $lines)];
    };

    controlSave($folder);
    file_put_contents("{$folder}/0.xml", '<testsuites><testcase');

    expect($run('verify', 'oauth-token', $folder, controlDigest($folder))[0])->toBe(1)
        ->and($run('verify', 'oauth-token', $folder, controlDigest($folder))[1])->toContain('Batch oauth-token: the record or the JUnit log of the mutant ');
});

/**
 * The witness of the plan that scripts/check-mutation.sh keeps in the shell: the digest of the plan file
 * when the check of the report saved it.
 */
function controlDigest(string $folder): string
{
    return Plan::digest($folder);
}

it('refuses a plan that is replaced or emptied after the control run starts', function (Closure $replace, string $problem): void {
    $passed = ['status' => '0', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => 'passed', 'Tests\Http\TokenTest::it reads the scopes' => 'passed'])];
    $folder = controlFolder([controlMutant(1), controlMutant(1, 'src/OAuth/Scopes.php', 'it reads the scopes')], [1 => $passed]);
    expect(controlSave($folder))->toBe([]);
    $digest = controlDigest($folder);
    $replace($folder);

    expect((new Control($folder, CONTROL_ROOT))->problems('oauth-token', $digest))->toBe(['Batch oauth-token: ' . $problem]);
})->with([
    'an empty object' => [fn (string $folder): int|false => file_put_contents("{$folder}/control-plan.json", '{}'), 'the plan of the control run is missing or unreadable (control-plan.json).'],
    'an empty list' => [fn (string $folder): int|false => file_put_contents("{$folder}/control-plan.json", '[]'), 'the plan of the control run is missing or unreadable (control-plan.json).'],
    'a plan with no kill' => [fn (string $folder) => (new Plan([]))->save($folder), 'the plan of the control run changed since the report check saved it (control-plan.json).'],
    'a plan with one kill less' => [fn (string $folder) => (new Plan(array_slice(Plan::load($folder)->kills ?? [], 0, 1)))->save($folder), 'the plan of the control run changed since the report check saved it (control-plan.json).'],
]);

it('refuses from the command line a plan that is emptied after the control run starts', function (string $plan): void {
    $passed = ['status' => '0', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => 'passed'])];
    $folder = controlFolder([controlMutant(1)], [1 => $passed]);
    controlSave($folder);
    $digest = controlDigest($folder);
    file_put_contents("{$folder}/control-plan.json", $plan);
    exec(PHP_BINARY . ' scripts/check-mutation-control.php verify oauth-token ' . escapeshellarg($folder) . ' ' . $digest . ' 2>&1', $lines, $code);

    expect($code)->toBe(1)
        ->and(implode(PHP_EOL, $lines))->toContain('Batch oauth-token: the plan of the control run');
})->with(['an empty object' => '{}', 'an empty list' => '[]']);

it('refuses a kill that the records give and the plan does not', function (): void {
    $passed = ['status' => '0', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => 'passed'])];
    $folder = controlFolder([controlMutant(1)], [1 => $passed]);
    controlSave($folder);
    $digest = controlDigest($folder);
    file_put_contents("{$folder}/9.record", sprintf("1\t%s/src/OAuth/Scopes.php\t1\n", CONTROL_ROOT));
    file_put_contents("{$folder}/9.xml", controlKill('Tests\Http\TokenTest', 'it checks the token'));

    expect((new Control($folder, CONTROL_ROOT))->problems('oauth-token', $digest))->toBe([
        'Batch oauth-token: the mutant src/OAuth/Scopes.php (record 9) in slot 1 is not in the plan of the control run, so its killing test was not checked.',
    ]);
});

it('refuses a control run of a slot that the plan does not give', function (): void {
    $passed = ['status' => '0', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => 'passed'])];
    $folder = controlFolder([controlMutant(1)], [1 => $passed, 5 => ['status' => '1', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => 'failed'])]]);
    controlSave($folder);

    expect((new Control($folder, CONTROL_ROOT))->problems('oauth-token', controlDigest($folder)))->toBe([
        'Batch oauth-token: the control run of slot 5 left files, but the plan has no test for this slot.',
    ]);
});

/**
 * A batch with one killed mutant, whose plan is saved and whose control run passes. $change alters the evidence after
 * the plan.
 *
 * @return list<string> The problems that the final check gives.
 */
function controlChanged(Closure $change, string $outcome = 'passed'): array
{
    $folder = controlFolder([controlMutant(1)], [1 => ['status' => '0', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => $outcome])]]);
    controlSave($folder);
    $digest = controlDigest($folder);
    $change($folder);

    return (new Control($folder, CONTROL_ROOT))->problems('oauth-token', $digest);
}

it('refuses a record whose exit code changed after the plan, and says what changed', function (string $record, string $change): void {
    $problems = controlChanged(fn (string $folder): int|false => file_put_contents("{$folder}/0.record", sprintf($record, CONTROL_ROOT)));

    expect($problems)->toBe([
        "Batch oauth-token: the record or the JUnit log of the mutant src/OAuth/Token.php (record 0) in slot 1 changed since the plan of the control run ({$change}), so its killing test cannot be trusted.",
    ]);
})->with([
    'status 2' => ["2\t%s/src/OAuth/Token.php\t1\n", 'exit code 1, now 2'],
    'status 0' => ["0\t%s/src/OAuth/Token.php\t1\n", 'exit code 1, now 0'],
    'other file' => ["1\t%s/src/OAuth/Scopes.php\t1\n", 'mutated file src/OAuth/Token.php, now src/OAuth/Scopes.php'],
    'other slot' => ["1\t%s/src/OAuth/Token.php\t2\n", 'slot 1, now 2'],
]);

it('refuses a journal that names another failed test, and tells it from a journal that is gone', function (): void {
    $problems = controlChanged(fn (string $folder): int|false => file_put_contents("{$folder}/0.xml", controlKill('Tests\Http\TokenTest', 'it is another test')));

    expect($problems)->toBe([
        'Batch oauth-token: the record or the JUnit log of the mutant src/OAuth/Token.php (record 0) in slot 1 changed since the plan of the control run (failed test Tests\Http\TokenTest::it checks the token, now Tests\Http\TokenTest::it is another test), so its killing test cannot be trusted.',
    ]);
});

it('refuses a journal that is valid XML and has no failed test, and says it changed', function (): void {
    $problems = controlChanged(fn (string $folder): int|false => file_put_contents("{$folder}/0.xml", controlJournal(['Tests\Http\TokenTest::it checks the token' => 'passed'])));

    expect($problems)->toBe([
        'Batch oauth-token: the record or the JUnit log of the mutant src/OAuth/Token.php (record 0) in slot 1 changed since the plan of the control run (its JUnit log has no failed test), so its killing test cannot be trusted.',
    ]);
});

it('names the batch, the source file and the slot of a record that is truncated after the plan', function (): void {
    $folder = controlFolder([controlMutant(1)], [1 => ['status' => '0', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => 'passed'])]]);
    controlSave($folder);
    $digest = controlDigest($folder);
    file_put_contents("{$folder}/0.record", '1\t');
    exec(PHP_BINARY . ' scripts/check-mutation-control.php verify oauth-token ' . escapeshellarg($folder) . ' ' . $digest . ' 2>&1', $lines, $code);

    expect($code)->toBe(1)
        ->and($lines)->toBe(['Batch oauth-token: the record or the JUnit log of the mutant src/OAuth/Token.php (record 0) in slot 1 is missing or unreadable since the plan of the control run, so its killing test cannot be checked.']);
});

it('refuses a record that is truncated and is not in the plan, and names the batch', function (): void {
    $folder = controlFolder([controlMutant(1)], [1 => ['status' => '0', 'journal' => controlJournal(['Tests\Http\TokenTest::it checks the token' => 'passed'])]]);
    controlSave($folder);
    $digest = controlDigest($folder);
    file_put_contents("{$folder}/7.record", '1');

    expect((new Control($folder, CONTROL_ROOT))->problems('oauth-token', $digest))->toBe([
        'Batch oauth-token: the mutation record 7.record is unreadable and is not in the plan of the control run.',
    ]);
});

it('gives the exit code of a control run that exits with a code and skips or does not run the test', function (string $outcome): void {
    $journal = $outcome === 'absent' ? ['Tests\Http\TokenTest::it is another test' => 'passed'] : ['Tests\Http\TokenTest::it checks the token' => $outcome];
    $folder = controlFolder([controlMutant(1)], [1 => ['status' => '1', 'journal' => controlJournal($journal)]]);

    expect(controlProblems($folder))->toBe([
        'Batch oauth-token: the control run of slot 1 did not run test Tests\Http\TokenTest::it checks the token, which killed 1 mutant: src/OAuth/Token.php (record 0).',
        'Batch oauth-token: the control run of slot 1 exited with code 1 and has no failed test among the tests that killed 1 mutant: src/OAuth/Token.php (record 0).',
    ]);
})->with([
    'a skipped test' => 'skipped',
    'a test that the filter did not select' => 'absent',
]);
