<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Mutation\Batches;
use PHPUnit\Framework\ExpectationFailedException;

/*
 * The mutation tests of the OAuth and rights domains run in batches, so that
 * each part is a short command. These tests make sure that the batches keep
 * the full scope: composer mutation first checks that each PHP file of a
 * domain is in exactly one batch, then runs all the batches.
 */

const MUTATION_ROOT = __DIR__ . '/../../..';

/**
 * @param array<string, string> $files Relative path and content of each file.
 */
function mutationFixture(array $files): string
{
    $root = sys_get_temp_dir() . '/bsfm-batches-' . bin2hex(random_bytes(6));
    foreach ($files as $path => $content) {
        if (! is_dir(dirname("$root/$path"))) {
            mkdir(dirname("$root/$path"), 0700, true);
        }

        file_put_contents("$root/$path", $content);
    }

    return $root;
}

/**
 * The mutation script, the worker script that it sources, its batch planner,
 * and a stub of the harness lock.
 *
 * @return array<string, string>
 */
function mutationScripts(): array
{
    return [
        'scripts/bench-workers.sh' => (string) file_get_contents(MUTATION_ROOT . '/scripts/bench-workers.sh'),
        'scripts/check-mutation.sh' => (string) file_get_contents(MUTATION_ROOT . '/scripts/check-mutation.sh'),
        'scripts/harness-lock.sh' => '',
        'scripts/mutation-batches.php' => (string) file_get_contents(MUTATION_ROOT . '/scripts/mutation-batches.php'),
    ];
}

function removeMutationFixture(string $root): void
{
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo) {
            $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
    }

    rmdir($root);
}

/**
 * @param list<array{name: string, domain: string, mode: int, min: float, files: list<string>}> $batches
 *
 * @return list<string>
 */
function mutationProblems(array $batches): array
{
    $root = mutationFixture([
        'phpunit.mutation.xml' => '<phpunit><testsuites>
            <testsuite name="one"><file>A.php</file></testsuite>
            <testsuite name="two"><file>B.php</file></testsuite>
        </testsuites></phpunit>',
        'src/OAuth/A.php' => '<?php',
        'src/OAuth/Inner/B.php' => '<?php',
        'src/OAuth/notes.txt' => 'not PHP',
        'src/Http/Guard.php' => '<?php',
        'src/Http/Other.php' => '<?php',
    ]);

    try {
        return Batches::fromArray([
            'domains' => ['oauth' => ['src/OAuth/', 'src/Http/Guard.php']],
            'batches' => $batches,
        ])->problems($root);
    } finally {
        removeMutationFixture($root);
    }
}

it('accepts batches that share out all the files of a domain', function (): void {
    expect(mutationProblems([
        ['name' => 'one', 'domain' => 'oauth', 'mode' => 0, 'min' => 50.0, 'files' => ['src/OAuth/A.php', 'src/Http/Guard.php']],
        ['name' => 'two', 'domain' => 'oauth', 'mode' => 1, 'min' => 0.0, 'files' => ['src/OAuth/Inner/B.php']],
    ]))->toBe([]);
});

it('refuses a domain file without batch', function (): void {
    expect(mutationProblems([
        ['name' => 'one', 'domain' => 'oauth', 'mode' => 0, 'min' => 50.0, 'files' => ['src/OAuth/A.php', 'src/Http/Guard.php']],
    ]))->toBe(['src/OAuth/Inner/B.php is in no mutation batch.']);
});

it('refuses a file in two batches', function (): void {
    expect(mutationProblems([
        ['name' => 'one', 'domain' => 'oauth', 'mode' => 0, 'min' => 50.0, 'files' => ['src/OAuth/A.php', 'src/Http/Guard.php']],
        ['name' => 'two', 'domain' => 'oauth', 'mode' => 1, 'min' => 50.0, 'files' => ['src/OAuth/Inner/B.php', 'src/OAuth/A.php']],
    ]))->toBe(['src/OAuth/A.php is in 2 mutation batches.']);
});

it('refuses a batch file outside its domain or missing', function (): void {
    expect(mutationProblems([
        ['name' => 'one', 'domain' => 'oauth', 'mode' => 0, 'min' => 50.0, 'files' => ['src/OAuth/A.php', 'src/Http/Guard.php', 'src/Http/Other.php']],
        ['name' => 'two', 'domain' => 'oauth', 'mode' => 1, 'min' => 50.0, 'files' => ['src/OAuth/Inner/B.php', 'src/OAuth/Gone.php']],
    ]))->toBe([
        'Batch one: src/Http/Other.php is not a PHP file of domain oauth.',
        'Batch two: src/OAuth/Gone.php is not a PHP file of domain oauth.',
    ]);
});

it('refuses an unknown domain, a route cache mode other than 0 or 1 and a score out of range', function (): void {
    expect(mutationProblems([
        ['name' => 'one', 'domain' => 'oauth', 'mode' => 2, 'min' => 100.5, 'files' => ['src/OAuth/A.php', 'src/Http/Guard.php', 'src/OAuth/Inner/B.php']],
        ['name' => 'two', 'domain' => 'mcp', 'mode' => 0, 'min' => -1.0, 'files' => []],
    ]))->toBe([
        'Batch one: the route cache mode must be 0 or 1.',
        'Batch one: the minimum score must be from 0 to 100.',
        'Batch two: the domain mcp is unknown.',
        'Batch two: the minimum score must be from 0 to 100.',
        'Batch two: it has no file.',
    ]);
});

it('refuses two batches with the same name', function (): void {
    expect(mutationProblems([
        ['name' => 'one', 'domain' => 'oauth', 'mode' => 0, 'min' => 50.0, 'files' => ['src/OAuth/A.php', 'src/Http/Guard.php']],
        ['name' => 'one', 'domain' => 'oauth', 'mode' => 1, 'min' => 50.0, 'files' => ['src/OAuth/Inner/B.php']],
    ]))->toBe(['Two batches have the name one.']);
});

it('makes composer mutation, and not composer check, run all the batches', function (): void {
    $composer = json_decode((string) file_get_contents(MUTATION_ROOT . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $batches = Batches::load(MUTATION_ROOT);

    expect($composer)->toBeArray();
    assert(is_array($composer));
    expect(Json::array($composer, 'scripts.check-steps'))->not->toContain('@mutation')
        ->and(Json::array($composer, 'scripts.mutation'))->toBe(['Composer\\Config::disableProcessTimeout', 'scripts/check-mutation.sh'])
        ->and($batches->select([]))->toBe($batches->batches);
});

it('makes composer mutation refuse a domain file without batch before any other step', function (): void {
    $root = mutationFixture([
        ...mutationScripts(),
        'src/OAuth/A.php' => '<?php',
        'src/OAuth/Inner/B.php' => '<?php',
        Batches::MANIFEST => json_encode([
            'domains' => ['oauth' => ['src/OAuth/']],
            'batches' => [['name' => 'one', 'domain' => 'oauth', 'mode' => 0, 'min' => 50.0, 'files' => ['src/OAuth/A.php']]],
        ], JSON_THROW_ON_ERROR),
    ]);
    symlink((string) realpath(MUTATION_ROOT . '/vendor'), "$root/vendor");

    try {
        // Without the HTTP bench settings, the other steps of the script fail with other messages.
        $process = proc_open(['bash', 'scripts/check-mutation.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, [
            'PATH' => (string) getenv('PATH'),
            'HTTP_TEST_PEST_PHP' => PHP_BINARY,
        ]);
        assert(is_resource($process));
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $status = proc_close($process);
    } finally {
        unlink("$root/vendor");
        removeMutationFixture($root);
    }

    expect($output)->toBe('src/OAuth/Inner/B.php is in no mutation batch.' . PHP_EOL)
        ->and($status)->toBe(1);
});

it('selects the named batches only, and refuses an unknown name', function (): void {
    $batches = Batches::load(MUTATION_ROOT);
    $first = $batches->batches[0];

    expect($batches->select([$first->name]))->toBe([$first])
        ->and(static fn (): array => $batches->select(['no-such-batch']))->toThrow(InvalidArgumentException::class, 'No mutation batch has the name no-such-batch.');
});

it('selects a repeated name once, in the order of its first occurrence', function (): void {
    $batches = Batches::load(MUTATION_ROOT);
    [$first, $second] = $batches->batches;

    expect($batches->select([$second->name, $first->name, $second->name, $first->name]))->toBe([$second, $first]);
});

/**
 * A copy of scripts/check-mutation.sh with one batch of route cache mode 0 and a stub of the HTTP
 * settings check.
 */
function oneModeMutationFixture(string $name = 'one'): string
{
    $root = mutationFixture([
        ...mutationScripts(),
        'scripts/check-http.sh' => '',
        'phpunit.mutation.xml' => '<phpunit><testsuites><testsuite name="' . $name . '"><file>OneTest.php</file></testsuite></testsuites></phpunit>',
        'src/OAuth/A.php' => '<?php',
        Batches::MANIFEST => json_encode([
            'domains' => ['oauth' => ['src/OAuth/']],
            'batches' => [['name' => $name, 'domain' => 'oauth', 'mode' => 0, 'min' => 50.0, 'files' => ['src/OAuth/A.php']]],
        ], JSON_THROW_ON_ERROR),
    ]);
    chmod("$root/scripts/check-http.sh", 0700);
    symlink((string) realpath(MUTATION_ROOT . '/vendor'), "$root/vendor");

    return $root;
}

it('refuses invalid mutation suites before it prints a batch', function (string $suites, string $problem): void {
    $root = oneModeMutationFixture();

    try {
        file_put_contents("$root/phpunit.mutation.xml", "<phpunit><testsuites>$suites</testsuites></phpunit>");
        $process = proc_open([PHP_BINARY, 'scripts/mutation-batches.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        assert(is_resource($process));
        $plan = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        $status = proc_close($process);
    } finally {
        removeMutationFixture($root);
    }

    expect($status)->toBe(1)
        ->and($plan)->toBe('')
        ->and($error)->toBe($problem . PHP_EOL);
})->with([
    'missing suite' => ['', 'Batch one has no test suite.'],
    'extra suite' => [
        '<testsuite name="one"><file>A.php</file></testsuite><testsuite name="other"><file>B.php</file></testsuite>',
        'Test suite other has no mutation batch.',
    ],
    'directory' => ['<testsuite name="one"><directory>tests</directory></testsuite>', 'Test suite one must list only files.'],
    'empty suite' => ['<testsuite name="one"> </testsuite>', 'Test suite one lists no file.'],
    'duplicate suite' => [
        '<testsuite name="one"><file>A.php</file></testsuite><testsuite name="one"><file>B.php</file></testsuite>',
        'Batch one has more than one test suite.',
    ],
]);

it('accepts the mutation manifest and its test suites', function (): void {
    expect(Batches::load(MUTATION_ROOT)->problems(MUTATION_ROOT))->toBe([]);
});

/**
 * Run the script of oneModeMutationFixture() on the CPUs of the list. Without the other HTTP bench
 * settings, the script stops at the first step that needs them.
 *
 * @return array{string, int} The output and the exit code.
 */
function runOneModeMutation(string $cpuList, string $processes): array
{
    $root = oneModeMutationFixture();

    try {
        $command = ['taskset', '--cpu-list', $cpuList, 'bash', 'scripts/check-mutation.sh'];
        $environment = ['PATH' => (string) getenv('PATH'), 'HTTP_TEST_PEST_PHP' => PHP_BINARY, 'HTTP_TEST_PROCESSES' => $processes];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $environment);
        assert(is_resource($process));
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

        return [$output, proc_close($process)];
    } finally {
        unlink("$root/vendor");
        removeMutationFixture($root);
    }
}

it('gives the 4 CPUs of a CI runner to the batch of one route cache mode', function (): void {
    [$output, $status] = runOneModeMutation('0-3', '4');

    // The script passes the CPU check, then stops at the first setting of the bench.
    expect($output)->toContain('HTTP_TEST_WORK: unbound variable')
        ->and($status)->toBe(1);
});

it('refuses more CPUs for each route cache mode than the process can use', function (): void {
    expect(runOneModeMutation('0-2', '4'))->toBe(['The mutation batches need 4 CPUs for each route cache mode.' . PHP_EOL, 2])
        ->and(runOneModeMutation('0-3', '0'))->toBe(['Set HTTP_TEST_PROCESSES to a positive number of CPUs for each route cache mode.' . PHP_EOL, 2]);
});

/**
 * The shell lines that write the records of the mutant processes: escaped mutants exit with 0,
 * killed mutants fail a test. The killed mutants fail the tests of $tests in turn.
 *
 * @param non-empty-list<string> $tests The names of the failed tests, as the JUnit log gives them.
 */
function mutantRecordCommands(string $root, int $escaped, int $killed, array $tests = ['it fails']): string
{
    $records = '';
    foreach ([...array_fill(0, $escaped, 0), ...array_fill(0, $killed, 1)] as $index => $status) {
        $records .= sprintf("printf '%d\\t%s\\t1\\n' > \"\$BSFM_MUTATION_RECORDS/%d.record\"\n", $status, "$root/src/OAuth/A.php", $index);
        $records .= $status === 0 ? '' : sprintf("echo %s > \"\$BSFM_MUTATION_RECORDS/%d.xml\"\n", escapeshellarg(mutantJournal($tests[$index % count($tests)])), $index);
    }

    return $records;
}

/**
 * The JUnit log of a mutant process that the test of this name killed.
 */
function mutantJournal(string $test): string
{
    $name = htmlspecialchars($test, ENT_COMPAT);

    return '<testsuites><testcase name="' . $name . '" file="tests/Http/OneTest.php::' . $name . '" class="Tests\\Http\\OneTest"><failure type="' . ExpectationFailedException::class . '">' . $name . "\n" . 'at tests/Http/OneTest.php:5</failure></testcase></testsuites>';
}

/**
 * The shell lines that answer a control run, which names its JUnit log: the test "it fails" passes,
 * fails or does not run, as FAKE_CONTROL says: pass, fail, nothing. With lose, it fails and deletes the
 * JUnit logs of the mutant processes. With empty-plan, it fails and replaces the plan with an empty object.
 * With crash, the test passes but the process exits with 1. With real, it starts the command of the control run, which is Pest,
 * and prints the name of each test of its JUnit log after "Ran: ".
 */
function controlRunCommands(): string
{
    return <<<'SH'
        case "$*" in
        *--log-junit*)
            for argument in "$@"; do
                [ "$previous" = --log-junit ] && journal=$argument
                previous=$argument
            done
            printf '%s\n' "Control: $2 seconds $*"
            if [ "$FAKE_CONTROL" = real ]; then
                shift 2
                status=0
                "$@" || status=$?
                grep -o 'testcase name="[^"]*"' "$journal" | sed 's/^/Ran: /'
                exit "$status"
            fi
            outcome='<failure type="PHPUnit\Framework\ExpectationFailedException">it fails</failure>'
            case "$FAKE_CONTROL" in pass|crash) outcome='' ;; esac
            [ "$FAKE_CONTROL" = lose ] && rm "$(dirname "$journal")"/[0-9]*.xml
            [ "$FAKE_CONTROL" = empty-plan ] && echo '{}' > "$(dirname "$journal")/control-plan.json"
            [ "$FAKE_CONTROL" = nothing ] || echo "<testsuites><testcase name=\"it fails\" class=\"Tests\\Http\\OneTest\">$outcome</testcase></testsuites>" > "$journal"
            [ "$FAKE_CONTROL" = pass ] && exit 0
            exit 1
            ;;
        esac

        SH . PHP_EOL;
}

/**
 * Stop at timeout, print its duration and write the records of the mutant processes instead of
 * starting Pest.
 *
 * @param non-empty-list<string> $tests The names of the tests that the killed mutants fail.
 */
function prepareBatchTimeoutProbe(string $root, string $report, int $escaped, int $killed, array $tests = ['it fails']): void
{
    $records = mutantRecordCommands($root, $escaped, $killed, $tests);
    file_put_contents("$root/timeout", '#!/bin/sh' . PHP_EOL . controlRunCommands() . $records . 'echo "Timeout: $2 seconds $*"' . PHP_EOL . 'echo ' . escapeshellarg($report));
    chmod("$root/timeout", 0700);
    foreach (['check-mutation-report', 'check-mutation-control'] as $script) {
        copy(MUTATION_ROOT . "/scripts/$script.php", "$root/scripts/$script.php");
    }
    foreach (['build-module', 'zip-folder'] as $script) {
        file_put_contents("$root/scripts/$script.php", '');
    }

    mkdir("$root/tests/Http/bin", 0700, true);
    $worker = "$root/tests/Http/bin/run-installed.sh";
    file_put_contents($worker, <<<'SH'
        #!/bin/sh
        set -eu
        ln -s "$0" "$BSFM_HTTP_WORKER_SLOT"
        while [ ! -e "$BSFM_HTTP_STOP" ]; do sleep .1; done
        SH);
    chmod($worker, 0700);
}

it('applies the CPU limit, timeout and minimum for each batch', function (string $name, string $processes, string $cpus, int $seconds, string $counts, string $score, int $expected, int $escaped, int $killed): void {
    $root = oneModeMutationFixture($name);
    $workers = count(explode(',', $cpus));

    try {
        prepareBatchTimeoutProbe($root, "  Mutations: $counts\n  Score:     $score%\n  Parallel:  $workers processes", $escaped, $killed);
        $process = proc_open(['taskset', '--cpu-list', '0-3', 'bash', 'scripts/check-mutation.sh'], [1 => ['pipe', 'w']], $pipes, $root, [
            'PATH' => "$root:" . (string) getenv('PATH'),
            'HTTP_TEST_WORK' => $root,
            'HTTP_TEST_BOOKSTACK' => $root,
            'HTTP_TEST_PROCESSES' => $processes,
            'FAKE_CONTROL' => 'pass',
        ]);
        assert(is_resource($process));
        $output = stream_get_contents($pipes[1]);
        $status = proc_close($process);
    } finally {
        unlink("$root/vendor");
        removeMutationFixture($root);
    }

    expect($output)->toContain("Timeout: $seconds seconds", " --testsuite=$name ", " taskset --cpu-list $cpus ")
        ->and($status)->toBe($expected);
    if ($expected === 1) {
        expect($output)->toContain('Raise min from 50.00 to 100.00');
    }
})->with([
    ['rights-module', '1', '0', 1620, '1 untested, 1 tested', '50.00', 0, 1, 1],
    ['rights-module', '2', '0', 960, '1 untested, 1 tested', '50.00', 0, 1, 1],
    ['rights-module', '4', '0', 960, '1 untested, 1 tested', '50.00', 0, 1, 1],
    ['rights-routing', '4', '0,1,2,3', 840, '1 untested, 1 tested', '50.00', 0, 1, 1],
    ['one', '1', '0', 1620, '1 untested, 1 tested', '50.00', 0, 1, 1],
    ['one', '2', '0,1', 660, '2 tested', '100.00', 1, 0, 2],
]);

/**
 * Run the batch "one" with two mutants that escaped and two that the test "it fails" killed in slot 1. The control run of the
 * stand-in for Pest ends as FAKE_CONTROL says. $change can change the copy of the scripts first.
 *
 * @param non-empty-list<string> $tests The names of the tests that the killed mutants fail.
 * @param int $escaped The mutants that no test killed. The score is 50 % when it equals $killed.
 *
 * @return array{string, int} The output and the exit code.
 */
function runControlledBatch(string $control, ?Closure $change = null, int $killed = 2, array $tests = ['it fails'], int $escaped = 2): array
{
    $root = oneModeMutationFixture();

    try {
        prepareBatchTimeoutProbe($root, "  Mutations: {$escaped} untested, {$killed} tested\n  Score:     50.00%\n  Parallel:  1 processes", $escaped, $killed, $tests);
        if ($change !== null) {
            $change($root);
        }

        $process = proc_open(['taskset', '--cpu-list', '0-3', 'bash', 'scripts/check-mutation.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, [
            'PATH' => "$root:" . (string) getenv('PATH'),
            'HTTP_TEST_WORK' => $root,
            'HTTP_TEST_BOOKSTACK' => $root,
            'HTTP_TEST_PROCESSES' => '1',
            'FAKE_CONTROL' => $control,
        ]);
        assert(is_resource($process));
        $output = str_replace($root . '/', '', stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));

        return [$output, proc_close($process)];
    } finally {
        is_link("$root/vendor") && unlink("$root/vendor");
        removeMutationFixture($root);
    }
}

/**
 * Make the batch "one" run real Pest in its control run, on the tests of the file tests/Http/OneTest.php that
 * the fixture gets. Pest takes the project root from its vendor folder, so the fixture gets its own copy of
 * the entry points: this gives the tests the class "Tests\Http\OneTest", as in the repository.
 */
function realPestControl(string $root, string $tests): void
{
    $vendor = (string) realpath(MUTATION_ROOT . '/vendor');
    unlink("$root/vendor");
    mkdir("$root/vendor/bin", 0700, true);
    $autoload = var_export("$vendor/autoload.php", true);
    file_put_contents("$root/vendor/autoload.php", "<?php\nreturn require $autoload;\n");
    copy("$vendor/bin/pest", "$root/vendor/bin/pest");
    symlink("$vendor/pestphp", "$root/vendor/pestphp");
    file_put_contents("$root/tests/Http/OneTest.php", "<?php\n\n$tests");
    replaceInMutationFixture("$root/phpunit.mutation.xml", '<file>OneTest.php</file>', '<file>tests/Http/OneTest.php</file>');
}

it('runs again, on the original code and in their slot, the tests that killed the mutants of a batch', function (): void {
    [$output, $status] = runControlledBatch('pass');

    expect($output)->toContain('Control: ', ' --testsuite=one ', ' taskset --cpu-list 0 ', '--filter /^Tests\\\\Http\\\\OneTest\\:\\:it fails$/')
        ->and($output)->toContain('Batch one: Score: 50.00%, minimum 50.00 %, exit 0')
        ->and($status)->toBe(0);
});

/**
 * Tests of the batch oauth-revocation, as its JUnit logs name them. Their names hold a comma, quotes, parentheses,
 * the option separator and an equal sign, and each of them killed mutants in this batch.
 */
const CONTROL_KILLERS = [
    'it deletes the codes, the tokens and the authorizations of a deleted account, and keeps those of the other accounts',
    'it can revoke tokens left without an authorization by an earlier version with data set "dataset "access token""',
    'it uses the token type hint when both tables have the same fingerprint with data set "(\'access_token\')"',
    'it requires a value when the admin command receives a client option with data set "(\'--client=\')"',
];

/**
 * The Pest file of the real-names check: the killers above and decoys. A decoy has the same start as a killer or the
 * same data sets, and no mutant.
 */
const CONTROL_TESTS = <<<'PHP'
    it('deletes the codes, the tokens and the authorizations of a deleted account, and keeps those of the other accounts', function (): void {
        expect(true)->toBeTrue();
    });
    it('rejects an unknown account in the admin command', function (): void {
        expect(true)->toBeTrue();
    });
    it('can revoke tokens left without an authorization by an earlier version', function (string $kind): void {
        expect($kind)->toBeString();
    })->with(['access token' => 'a', 'refresh token' => 'r']);
    it('uses the token type hint when both tables have the same fingerprint', function (string $hint): void {
        expect($hint)->toBeString();
    })->with(['access_token', 'refresh_token']);
    it('requires a value when the admin command receives a client option', function (string $option): void {
        expect($option)->toBeString();
    })->with(['--client', '--client=']);
    PHP;

it('selects literal test names with data set separators', function (): void {
    $tests = <<<'PHP'
        it('reads #42', fn () => expect(true)->toBeTrue());
        it('reads @home/path', fn () => expect(true)->toBeTrue());
        it('reads @home/path twice', fn () => expect(true)->toBeTrue());
        PHP;
    $names = ['it reads #42', 'it reads @home/path'];
    [$output, $status] = runControlledBatch('real', fn (string $root) => realPestControl($root, $tests), tests: $names);

    preg_match_all('/^Ran: testcase name="(.*)"$/m', $output, $ran);
    expect($ran[1])->toBe($names)
        ->and($status)->toBe(0);
});

it('runs again exactly the tests that killed a mutant, whatever characters their names hold', function (): void {
    [$output, $status] = runControlledBatch('real', fn (string $root) => realPestControl($root, CONTROL_TESTS), 4, CONTROL_KILLERS, 4);

    preg_match_all('/^Ran: testcase name="(.*)"$/m', $output, $ran);
    $names = array_map(html_entity_decode(...), $ran[1]);
    sort($names);
    $expected = CONTROL_KILLERS;
    sort($expected);

    expect($names)->toBe($expected)
        ->and($output)->toContain('Control of batch one: exit 0')
        ->and($status)->toBe(0);
});

it('refuses a batch when a test that killed a mutant fails on the original code in its slot', function (): void {
    [$output, $status] = runControlledBatch('fail');

    expect($output)->toContain('Batch one: test Tests\Http\OneTest::it fails killed 2 mutants in slot 1: src/OAuth/A.php (record 2), src/OAuth/A.php (record 3), but it fails on the original code in slot 1.')
        ->and($output)->toContain('exit 1')
        ->and($status)->toBe(1);
});

it('refuses a batch whose control run leaves no log', function (): void {
    [$output, $status] = runControlledBatch('nothing');

    expect($output)->toContain('Batch one: the control run of slot 1 has no readable JUnit log, so it does not check the tests that killed 2 mutants: src/OAuth/A.php (record 2), src/OAuth/A.php (record 3).')
        ->and($status)->toBe(1);
});

it('refuses a batch whose control run fails a test and loses the journals of the mutants', function (): void {
    [$output, $status] = runControlledBatch('lose');

    expect($output)->toContain('Batch one: test Tests\Http\OneTest::it fails killed 2 mutants in slot 1: src/OAuth/A.php (record 2), src/OAuth/A.php (record 3), but it fails on the original code in slot 1.')
        ->and($output)->toContain('Batch one: the record or the JUnit log of the mutant src/OAuth/A.php (record 2) in slot 1 is missing or unreadable since the plan of the control run')
        ->and($output)->toContain('Control of batch one: exit 1')
        ->and($status)->toBe(1);
});

it('refuses a batch whose journals or records are lost between the check of the report and the plan', function (string $lost): void {
    [$output, $status] = runControlledBatch('pass', function (string $root) use ($lost): void {
        replaceInMutationFixture("$root/scripts/check-mutation.sh", 'plan=$("$pest_php" scripts/check-mutation-control.php', "rm \"\$records\"/[0-9]*.$lost\nplan=\$(\"\$pest_php\" scripts/check-mutation-control.php");
    });

    expect($output)->toContain('Batch one: the record or the JUnit log of the mutant src/OAuth/A.php (record 2) in slot 1 is missing or unreadable since the plan')
        ->and($output)->toContain('Batch one: the record or the JUnit log of the mutant src/OAuth/A.php (record 3) in slot 1 is missing or unreadable since the plan')
        ->and($output)->toContain('--filter /^Tests\\\\Http\\\\OneTest\\:\\:it fails$/')
        ->and($output)->toContain('Batch one: Score: 50.00%, minimum 50.00 %, exit 1')
        ->and($status)->toBe(1);
})->with(['the journals' => 'xml', 'the records' => 'record']);

it('refuses a batch whose plan is emptied after the control run starts', function (): void {
    [$output, $status] = runControlledBatch('empty-plan');

    expect($output)->toContain('Batch one: the plan of the control run is missing or unreadable (control-plan.json).')
        ->and($output)->toContain('Control of batch one: exit 1')
        ->and($status)->toBe(1);
});

it('refuses a batch whose control process fails, though its status is lost', function (): void {
    [$output, $status] = runControlledBatch('crash', function (string $root): void {
        replaceInMutationFixture("$root/scripts/check-mutation.sh", 'echo "$status" >"$records/control-$slot.status"', 'echo 0 >"$records/control-$slot.status"');
    });

    expect($output)->toContain('Control of batch one: exit 1')
        ->and($status)->toBe(1);
});

it('accepts a batch with no killed mutant and no control run', function (): void {
    [$output, $status] = runControlledBatch('nothing', function (string $root): void {
        replaceInMutationFixture("$root/tests/Mutation/batches.json", '"min":50', '"min":0');
    }, 0);

    expect($output)->not->toContain('Control: ')
        ->and($output)->toContain('Control of batch one: exit 0')
        ->and($output)->toContain('Batch one: Score: 50.00%, minimum 0.00 %, exit 0')
        ->and($status)->toBe(0);
});

/**
 * Replace text in a file of the copy of the scripts, and fail when the text is not there.
 */
function replaceInMutationFixture(string $file, string $search, string $replace): void
{
    $content = (string) file_get_contents($file);
    expect($content)->toContain($search);
    file_put_contents($file, str_replace($search, $replace, $content));
}

it('refuses a batch when any phase after the mutants takes the batch over its limit', function (string $phase): void {
    [$output, $status] = runControlledBatch('pass', function (string $root) use ($phase): void {
        replaceInMutationFixture("$root/scripts/check-mutation.sh", 'limit=$((processes == 1 ? 1620 : 660))', 'limit=1');
        if ($phase === 'control') {
            replaceInMutationFixture("$root/timeout", "printf '%s\\n' \"Control:", "sleep 3\nprintf '%s\\n' \"Control:");
        } else {
            replaceInMutationFixture("$root/scripts/check-mutation-control.php", '$records = $command', "if (\$command === '$phase') {\n    sleep(3);\n}\n\$records = \$command");
        }
    });

    expect($output)->toContain('Batch one: took ')
        ->and($output)->toContain(' s, over its limit of 1 s.')
        ->and($output)->toContain('Batch one: Score: 50.00%, minimum 50.00 %, exit 1')
        ->and($status)->toBe(1);
})->with(['plan', 'control', 'verify']);

it('does not refuse a batch that ends inside its limit', function (): void {
    [$output, $status] = runControlledBatch('pass');

    expect($output)->not->toContain('over its limit')
        ->and($status)->toBe(0);
});
